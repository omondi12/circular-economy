<?php

namespace App\Services;

use App\Models\GovernmentEntity;
use App\Models\NextAction;
use App\Models\Opportunity;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\SalesPipeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * The rules of the sales pipeline (2026-11-30, Prompt v2 sections 5 and 13): who sees and moves which
 * opportunities, what a stage change needs, the Go/No-Go checkpoint and next actions. Every change goes through
 * Opportunity::moveTo(), so it lands in the stage history and the audit log.
 */
class OpportunityService
{
    /**
     * Next actions must fall within this many days of the report or of today.
     */
    public const NEXT_ACTION_WINDOW_DAYS = 180;

    /**
     * The opportunities a user may see: an RM their own clients', a supervisor their team's (and their own),
     * the Head of Sales and admins every one. Others none.
     */
    public function visibleTo(User $user): Builder
    {
        $query = Opportunity::query();

        return match (true) {
            $user->isAdmin() || $user->isHeadOfSales() || $user->isOfficeAdmin() => $query,
            $user->isSupervisor() => $query->ownedBy([$user->id, ...$user->rms()->pluck('id')->all()]),
            $user->isRm() => $query->ownedBy([$user->id]),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public function canSee(User $user, Opportunity $opportunity): bool
    {
        return $user->isAdmin() || $user->isHeadOfSales() || $user->isOfficeAdmin()
            || $user->isHeadOfOperations() || $user->isExecutionManager() || $this->canManage($user, $opportunity);
    }

    /**
     * May move its stage and log on it: the owning RM, the owner's supervisor, the Head of Sales, an admin.
     */
    public function canManage(User $user, Opportunity $opportunity): bool
    {
        if ($user->isAdmin() || $user->isHeadOfSales()) {
            return true;
        }

        $ownerId = $opportunity->ownerRmId();
        if ($ownerId === null) {
            return false;
        }
        if ($ownerId === $user->id) {
            return true;
        }

        return $user->isSupervisor() && User::whereKey($ownerId)->where('supervisor_id', $user->id)->exists();
    }

    /**
     * May override the stage order or decide Go/No-Go: the owner's supervisor, the Head of Sales, an admin.
     */
    public function canOverride(User $user, Opportunity $opportunity): bool
    {
        return $user->isAdmin() || $user->isHeadOfSales() || ($user->isSupervisor() && $this->canManage($user, $opportunity));
    }

    /**
     * The client's opportunity for a lot. A "to be confirmed" opportunity takes the lot the first time one is chosen
     * (the Classify lot step); otherwise a new one starts at Prospecting.
     */
    public function forClientLot(StateCorporation|GovernmentEntity $client, int $lot, ?User $actor = null): Opportunity
    {
        $existing = $client->opportunities()->where('lot', $lot)->first();
        if ($existing) {
            return $existing;
        }

        $unclassified = $client->opportunities()->where('lot', 0)->first();
        if ($unclassified) {
            $unclassified->lot = $lot;
            $unclassified->moveTo([], 'rm', 'Lot classified: '.SalesPipeline::LOTS[$lot], $actor?->id);

            return $unclassified;
        }

        $opportunity = new Opportunity([
            $client instanceof StateCorporation ? 'state_corporation_id' : 'government_entity_id' => $client->id,
            'lot' => $lot,
        ]);
        $opportunity->moveTo(['stage' => SalesPipeline::PROSPECTING, 'status' => SalesPipeline::ACTIVE], 'rm', 'New opportunity for '.SalesPipeline::LOTS[$lot], $actor?->id);

        return $opportunity;
    }

    /**
     * Move an open opportunity to another stage. Forward one step needs the stage's exit criteria ticked (and a Go
     * decision to leave Proposal); going back needs a reason; skipping stages needs an override by a supervisor,
     * the Head of Sales or an admin. Won only comes from an approved job order.
     *
     * @param  list<string>  $criteria  the exit criteria ticked
     *
     * @throws ValidationException
     */
    public function changeStage(Opportunity $opportunity, string $to, User $actor, string $note, array $criteria = [], bool $override = false): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['stage' => $message]);

        if (! $opportunity->isOpen()) {
            $fail('This opportunity is closed ('.SalesPipeline::OUTCOMES[$opportunity->outcome].').');
        }
        if (! array_key_exists($to, SalesPipeline::STAGES) || $to === $opportunity->stage) {
            $fail('Choose a different stage.');
        }
        if (mb_strlen(trim($note)) < 5) {
            $fail('Write a note on why the stage changes.');
        }

        $from = SalesPipeline::stageIndex($opportunity->stage);
        $target = SalesPipeline::stageIndex($to);
        $source = 'rm';

        if ($target > $from + 1 || $override) {
            if (! $this->canOverride($actor, $opportunity)) {
                $fail('Skipping stages needs your supervisor, the Head of Sales or an admin.');
            }
            $source = 'admin';
        } elseif ($target === $from + 1) {
            $missing = array_diff(SalesPipeline::EXIT_CRITERIA[$opportunity->stage], $criteria);
            if ($opportunity->stage === SalesPipeline::PROPOSAL) {
                $missing = array_diff($missing, ['Go decision by the supervisor']);
                if ($opportunity->go_no_go !== 'go') {
                    $fail('Proposal and Compliance needs a Go decision by the supervisor first.');
                }
            }
            if ($missing !== []) {
                $fail('Tick every exit criterion first: '.implode('; ', $missing).'.');
            }
        }

        if ($to === SalesPipeline::PROPOSAL && $opportunity->go_no_go === null) {
            $opportunity->go_no_go = 'pending';
        }

        $opportunity->moveTo(['stage' => $to], $source, ($target < $from ? 'Moved back: ' : '').trim($note), $actor->id);
    }

    /**
     * The supervisor's Go/No-Go at Proposal and Compliance. No-Go closes the opportunity as lost.
     *
     * @throws ValidationException
     */
    public function decideGoNoGo(Opportunity $opportunity, string $decision, User $actor, string $note): void
    {
        if (! $this->canOverride($actor, $opportunity)) {
            throw ValidationException::withMessages(['decision' => 'Only the supervisor, the Head of Sales or an admin decides Go or No-Go.']);
        }
        if ($opportunity->stage !== SalesPipeline::PROPOSAL || ! $opportunity->isOpen()) {
            throw ValidationException::withMessages(['decision' => 'Go/No-Go is decided at Proposal and Compliance.']);
        }

        $opportunity->go_no_go = $decision === 'go' ? 'go' : 'no_go';
        $opportunity->outcome_reason = $decision === 'go' ? null : 'No-Go: '.$note;
        $opportunity->moveTo($decision === 'go' ? [] : ['outcome' => 'lost'], 'approval', ($decision === 'go' ? 'Go: ' : 'No-Go: ').$note, $actor->id);
    }

    /**
     * A dated next action. Open ones are closed when $replaceOpen (a report sets the one next step).
     *
     * @throws ValidationException
     */
    public function addNextAction(Opportunity $opportunity, string $type, string $due, ?string $note, User $owner, ?int $reportId = null, ?Carbon $from = null, bool $replaceOpen = true): NextAction
    {
        $from ??= today();
        $dueDate = Carbon::parse($due)->startOfDay();

        if (! array_key_exists($type, SalesPipeline::ACTION_TYPES)) {
            throw ValidationException::withMessages(['next_action_type' => 'Choose what the next action is.']);
        }
        if ($dueDate->lte($from) || $dueDate->gt($from->copy()->addDays(self::NEXT_ACTION_WINDOW_DAYS))) {
            throw ValidationException::withMessages(['next_action_due' => 'The next action date must be after '.$from->format('j M Y').' and within '.self::NEXT_ACTION_WINDOW_DAYS.' days. Check the year.']);
        }

        if ($replaceOpen) {
            $opportunity->nextActions()->where('status', 'open')->update(['status' => 'done', 'done_at' => now()]);
        }

        return $opportunity->nextActions()->create([
            'type' => $type, 'due_date' => $dueDate, 'note' => $note, 'owner_id' => $owner->id, 'client_report_id' => $reportId, 'status' => 'open',
        ]);
    }
}
