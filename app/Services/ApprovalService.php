<?php

namespace App\Services;

use App\Models\ApprovalDelegate;
use App\Models\ApprovalStep;
use App\Models\AuditLog;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\Lso;
use App\Models\Opportunity;
use App\Models\SalesRequest;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\ExecutionPipeline;
use App\Support\SalesPipeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One approval chain for job orders, account closings and delete requests (2026-11-30, Prompt v2 section 7):
 * the RM submits, the RM's supervisor approves, returns or rejects, then the Head of Sales decides. An admin can act
 * at either level. When approved: a job order goes to execution and the opportunity is Won; a closing sets the
 * outcome; a delete archives the client. Every step is stored and audited.
 */
class ApprovalService
{
    /**
     * Submit a request. An RM with no supervisor goes straight to the Head of Sales.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function submit(string $type, StateCorporation|GovernmentEntity $client, ?Opportunity $opportunity, array $data, User $rm): SalesRequest
    {
        if ($opportunity && $type !== 'job_order_cancel' && SalesRequest::pending()->where('type', $type)->where('opportunity_id', $opportunity->id)->exists()) {
            throw ValidationException::withMessages(['type' => 'A '.strtolower(SalesRequest::TYPES[$type]).' request for this opportunity is already waiting for approval.']);
        }
        if ($type === 'delete') {
            $this->assertDeletable($client);
        }
        if ($type === 'job_order_cancel') {
            $jobOrder = JobOrder::find($data['job_order_id'] ?? 0);
            if (! $jobOrder?->isOpen()) {
                throw ValidationException::withMessages(['reason' => 'Only a job order still in execution can be cancelled.']);
            }
            if (SalesRequest::pending()->where('type', $type)->get()->contains(fn (SalesRequest $r) => (int) ($r->data['job_order_id'] ?? 0) === $jobOrder->id)) {
                throw ValidationException::withMessages(['reason' => 'A cancellation for this job order is already waiting for approval.']);
            }
        }

        return DB::transaction(function () use ($type, $client, $opportunity, $data, $rm) {
            $request = SalesRequest::create([
                'type' => $type,
                'opportunity_id' => $opportunity?->id,
                $client instanceof StateCorporation ? 'state_corporation_id' : 'government_entity_id' => $client->id,
                'status' => $rm->supervisor_id ? 'submitted' : 'supervisor_approved',
                'version' => 1,
                'data' => $data,
                'submitted_by' => $rm->id,
                'submitted_at' => now(),
            ]);
            $this->step($request, 'rm', 'submit', $rm, $rm->supervisor_id ? ($data['rm_comments'] ?? null) : 'No supervisor: sent straight to the Head of Sales.');
            AuditLog::record('sales_request.submitted', $request, ['type' => $type, 'client' => $client->name]);

            return $request;
        });
    }

    /**
     * Whether this user decides the request at its current level.
     */
    public function canAct(User $user, SalesRequest $request): bool
    {
        return $this->entitled($user, $request) || $this->standingInFor($user, $request) !== null;
    }

    /**
     * Decides at this level in their own right: the submitter's supervisor, then the Head of Sales; admins at both.
     */
    private function entitled(User $user, SalesRequest $request): bool
    {
        return match ($request->status) {
            'submitted' => $user->isAdmin() || ($user->isSupervisor() && $request->submitter?->supervisor_id === $user->id),
            'supervisor_approved' => $user->isAdmin() || $user->isHeadOfSales(),
            default => false,
        };
    }

    /**
     * The approver this user stands in for on this request today, if any.
     */
    public function standingInFor(User $user, SalesRequest $request): ?User
    {
        return ApprovalDelegate::active()->where('delegate_id', $user->id)->with('user')->get()->pluck('user')->filter()
            ->first(fn (User $approver) => $approver->is_active && $approver->id !== $request->submitted_by && $this->entitled($approver, $request));
    }

    /**
     * Requests this user can see: their own, their team's (supervisor), every one (Head of Sales, admin).
     */
    public function visibleTo(User $user): Builder
    {
        $query = SalesRequest::query();

        return match (true) {
            $user->isAdmin() || $user->isHeadOfSales() => $query,
            $user->isSupervisor() => $query->whereIn('submitted_by', [$user->id, ...$user->rms()->pluck('id')->all()]),
            default => $query->where('submitted_by', $user->id),
        };
    }

    /**
     * Approve, return or reject at the current level. Returning or rejecting needs a comment.
     *
     * @throws ValidationException
     */
    public function act(SalesRequest $request, User $user, string $action, ?string $comment): void
    {
        if (! $this->canAct($user, $request)) {
            throw ValidationException::withMessages(['action' => 'This request is not waiting for your decision.']);
        }
        if (! in_array($action, ['approve', 'return', 'reject'], true)) {
            throw ValidationException::withMessages(['action' => 'Choose approve, return or reject.']);
        }
        if ($action !== 'approve' && mb_strlen(trim((string) $comment)) < 5) {
            throw ValidationException::withMessages(['comment' => 'Give the reason.']);
        }

        DB::transaction(function () use ($request, $user, $action, $comment) {
            $level = $request->status === 'submitted' ? 'supervisor' : 'head_of_sales';
            $for = $this->entitled($user, $request) ? null : $this->standingInFor($user, $request);
            $this->step($request, $level, $action, $user, ($for ? 'Standing in for '.$for->name.'. ' : '').$comment);

            $request->status = match (true) {
                $action === 'return' => 'returned',
                $action === 'reject' => 'rejected',
                $level === 'supervisor' => 'supervisor_approved',
                default => 'approved',
            };
            if (in_array($request->status, ['rejected', 'approved'], true)) {
                $request->decided_at = now();
            }
            $request->save();

            AuditLog::record('sales_request.'.$action, $request, ['type' => $request->type, 'level' => $level, 'comment' => $comment]);

            if ($request->status === 'approved') {
                $this->apply($request, $user);
            }
        });
    }

    /**
     * The RM sends a returned request again with corrected fields: a new version.
     *
     * @param  array<string, mixed>  $data
     */
    public function resubmit(SalesRequest $request, array $data, User $rm): void
    {
        if ($request->status !== 'returned' || $request->submitted_by !== $rm->id) {
            throw ValidationException::withMessages(['action' => 'Only a returned request can be sent again, by the RM who submitted it.']);
        }

        $request->update(['data' => $data, 'version' => $request->version + 1, 'status' => $rm->supervisor_id ? 'submitted' : 'supervisor_approved', 'submitted_at' => now()]);
        $this->step($request, 'rm', 'submit', $rm, $data['rm_comments'] ?? null);
        AuditLog::record('sales_request.resubmitted', $request, ['version' => $request->version]);
    }

    public function withdraw(SalesRequest $request, User $rm): void
    {
        if ($request->submitted_by !== $rm->id || ! in_array($request->status, ['submitted', 'supervisor_approved', 'returned'], true)) {
            throw ValidationException::withMessages(['action' => 'This request can no longer be withdrawn.']);
        }

        $request->update(['status' => 'withdrawn', 'decided_at' => now()]);
        $this->step($request, 'rm', 'withdraw', $rm, null);
        AuditLog::record('sales_request.withdrawn', $request, []);
    }

    /**
     * A client can be archived only with no open job order, no unpaid LSO and no other request waiting.
     *
     * @throws ValidationException
     */
    public function assertDeletable(StateCorporation|GovernmentEntity $client, ?SalesRequest $except = null): void
    {
        $column = $client instanceof StateCorporation ? 'state_corporation_id' : 'government_entity_id';
        $lsoColumns = $client instanceof StateCorporation ? ['state_corporation_id'] : ['institution_id', 'state_department_id', 'ministry_id'];

        $reasons = array_filter([
            JobOrder::open()->where($column, $client->id)->exists() ? 'it has a job order in execution' : null,
            Lso::whereIn('status', [Lso::STATUS_RECORDED, Lso::STATUS_ACTIVE])->where(fn ($q) => collect($lsoColumns)->each(fn ($c) => $q->orWhere($c, $client->id)))->exists() ? 'it has an LSO not yet fully paid' : null,
            SalesRequest::pending()->where($column, $client->id)->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists() ? 'another request for it is waiting for approval' : null,
        ]);

        if ($reasons !== []) {
            throw ValidationException::withMessages(['type' => $client->name.' can\'t be deleted: '.implode(', ', $reasons).'.']);
        }
    }

    /**
     * The system action of an approved request.
     */
    private function apply(SalesRequest $request, User $approver): void
    {
        $data = $request->data;
        $opportunity = $request->opportunity;
        $client = $request->client();

        match ($request->type) {
            'job_order' => $this->createJobOrder($request, $opportunity, $approver),
            'closing' => $opportunity?->fill([
                'outcome_reason' => trim(($data['reason_label'] ?? '').' '.($data['reason'] ?? '')),
                'revisit_date' => $data['revisit_date'] ?? null,
            ])->moveTo(['outcome' => SalesPipeline::CLOSING_TYPES[$data['closing_type']]['outcome']], 'approval', 'Account closing approved: '.SalesPipeline::CLOSING_TYPES[$data['closing_type']]['label'], $approver->id),
            'delete' => $this->archive($request, $client, $approver),
            'job_order_cancel' => $this->cancelJobOrder($request, $approver),
        };
    }

    private function createJobOrder(SalesRequest $request, ?Opportunity $opportunity, User $approver): void
    {
        $data = $request->data;
        $client = $request->client();

        // Rejected by the Head of Operations and approved again: the same job order (and number) goes back to them
        $jobOrder = $request->jobOrder()->rejectedByOperations()->first() ?? new JobOrder(['number' => JobOrder::nextNumber()]);
        $jobOrder->fill([
            'status_reason' => null,
            'assigned_at' => null,
            'sales_request_id' => $request->id,
            'opportunity_id' => $opportunity?->id,
            'state_corporation_id' => $request->state_corporation_id,
            'government_entity_id' => $request->government_entity_id,
            'lot' => (int) $data['lot'],
            'rm_id' => $request->submitted_by,
            'stage' => ExecutionPipeline::RECEIVED,
            'status' => 'in_progress',
            // Proposed automatically; the Head of Operations accepts it (or picks someone else) before work starts
            'execution_manager_id' => JobOrder::proposeManager()?->id,
            'items' => $data['items'] ?? null,
            'hazardous' => (bool) ($data['hazardous'] ?? false),
            'quantity' => $data['quantity'] ?? null,
            'unit' => $data['unit'] ?? null,
            'frequency' => $data['frequency'] ?? null,
            'location' => $data['location'] ?? null,
            'site_contact' => $data['site_contact'] ?? null,
            'value_minor' => (int) round(((float) ($data['value'] ?? 0)) * 100),
            'pricing_basis' => $data['pricing_basis'] ?? null,
            'payment_terms' => $data['payment_terms'] ?? null,
            'reference' => $data['reference'] ?? null,
            'reference_date' => $data['reference_date'] ?? null,
            'start_date' => $data['start_date'] ?? null,
            'special_requirements' => $data['special_requirements'] ?? null,
            'planned_collections' => $data['planned_collections'] ?? null,
            'stage_changed_at' => now(),
        ])->save();
        $jobOrder->history()->create([
            'to_stage' => ExecutionPipeline::RECEIVED, 'to_status' => 'in_progress', 'user_id' => $approver->id,
            'note' => 'Job order approved by '.$approver->name.' for '.$client?->name.'. With the Head of Operations to accept'.($jobOrder->executionManager ? '; proposed: '.$jobOrder->executionManager->name : '').'.', 'created_at' => now(),
        ]);
        AuditLog::record('job_order.created', $jobOrder, ['number' => $jobOrder->number, 'client' => $client?->name, 'lot' => $jobOrder->lot]);

        $opportunity?->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => SalesPipeline::WON], 'approval', 'Job order '.$jobOrder->number.' approved', $approver->id);
    }

    /**
     * An approved cancellation: the job order stops, and its opportunity is open again at Closing.
     */
    private function cancelJobOrder(SalesRequest $request, User $approver): void
    {
        $jobOrder = JobOrder::find($request->data['job_order_id'] ?? 0);
        if (! $jobOrder?->isOpen()) {
            return;
        }

        $reason = (string) ($request->data['reason'] ?? '');
        $jobOrder->update(['status' => 'cancelled', 'status_reason' => $reason]);
        $jobOrder->history()->create(['to_stage' => $jobOrder->stage, 'to_status' => 'cancelled', 'user_id' => $approver->id, 'note' => 'Cancellation approved: '.$reason, 'created_at' => now()]);
        AuditLog::record('job_order.cancelled', $jobOrder, ['number' => $jobOrder->number, 'reason' => $reason]);

        $jobOrder->opportunity?->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => null], 'approval', 'Job order '.$jobOrder->number.' cancelled', $approver->id);
    }

    private function archive(SalesRequest $request, StateCorporation|GovernmentEntity|null $client, User $approver): void
    {
        if (! $client) {
            return;
        }

        $this->assertDeletable($client, $request);

        foreach ($client->opportunities()->whereNull('outcome')->get() as $opportunity) {
            $opportunity->outcome_reason = 'Account deleted: '.($request->data['reason'] ?? '');
            $opportunity->moveTo(['outcome' => 'archived'], 'approval', 'Delete request approved', $approver->id);
        }

        AuditLog::record('client.archived', $client, ['client' => $client->name, 'reason' => $request->data['reason'] ?? null]);
        $client->delete();
    }

    private function step(SalesRequest $request, string $level, string $action, User $user, ?string $comment): ApprovalStep
    {
        return $request->steps()->create([
            'level' => $level, 'action' => $action, 'user_id' => $user->id, 'comment' => $comment, 'version' => $request->version, 'created_at' => now(),
        ]);
    }
}
