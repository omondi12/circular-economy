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

    /**
     * The sales pipeline at a glance over these opportunities (2026-12-02, the boss): the open ones at each stage,
     * and how the closed ones ended: as a job order (won) or dropped (any other outcome).
     *
     * @param  Builder<Opportunity>  $opportunities
     * @return array{stages: array<string, int>, won: int, dropped: int}
     */
    public function stageSummary(Builder $opportunities): array
    {
        $open = (clone $opportunities)->whereNull('outcome')->toBase()->selectRaw('stage, count(*) as total')->groupBy('stage')->pluck('total', 'stage');

        return [
            'stages' => collect(SalesPipeline::STAGES)->map(fn (string $label, string $stage) => (int) ($open[$stage] ?? 0))->all(),
            'won' => (clone $opportunities)->where('outcome', SalesPipeline::WON)->count(),
            'dropped' => (clone $opportunities)->whereNotNull('outcome')->where('outcome', '!=', SalesPipeline::WON)->count(),
        ];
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
     * Move an open opportunity to another stage, forward, back or skipping, with a note (2026-11-30, the boss: no
     * supervisor approval between stages; approval is only for job orders and their cancellation). The stage's exit
     * criteria are a checklist: the ones ticked are kept in the history note. Won only comes from an approved job order.
     *
     * @param  list<string>  $criteria  the exit criteria ticked
     *
     * @throws ValidationException
     */
    public function changeStage(Opportunity $opportunity, string $to, User $actor, string $note, array $criteria = []): void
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

        $back = SalesPipeline::stageIndex($to) < SalesPipeline::stageIndex($opportunity->stage);
        $ticked = array_values(array_intersect(SalesPipeline::EXIT_CRITERIA[$opportunity->stage], $criteria));

        $opportunity->moveTo(['stage' => $to], 'rm', ($back ? 'Moved back: ' : '').trim($note).($ticked ? ' [Done: '.implode('; ', $ticked).']' : ''), $actor->id);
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
