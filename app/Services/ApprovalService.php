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
 * at every level. When approved: a job order goes to execution and the opportunity is Won; a closing sets the
 * outcome; a delete archives the client. Every step is stored and audited.
 *
 * Job orders (2026-12-07, the boss): the Sales Admin fills every job order (an RM asks them for one, JobOrderAsk) and
 * it goes straight to the Head of Sales; if returned, it comes back to the Sales Admin. The job order counts for the
 * client's RM (sales_requests.rm_id). For a Lot 1 job order the Sales Admin also uploads the LSO, and WIC records it
 * when the Head of Sales approves. A job order an RM sent before this still passes the Sales Admin to be checked. A
 * deactivated supervisor is skipped (supervisors were all deactivated that day, until the boss decides their part).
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
                'status' => $this->firstLevel($type, $rm),
                'version' => 1,
                'data' => $data,
                'submitted_by' => $rm->id,
                'rm_id' => $this->fillsForTheRm($type, $rm) ? $opportunity?->ownerRmId() : $rm->id,
                'submitted_at' => now(),
            ]);
            $this->step($request, 'rm', 'submit', $rm, $this->submitNote($request, $rm, $data['rm_comments'] ?? null));
            AuditLog::record('sales_request.submitted', $request, ['type' => $type, 'client' => $client->name]);

            return $request;
        });
    }

    /**
     * Where a request starts: with the RM's supervisor if they have an active one, else the next level.
     */
    private function firstLevel(string $type, User $rm): string
    {
        if ($this->fillsForTheRm($type, $rm)) {
            return 'supervisor_approved'; // filled in by the Sales Admin (or an admin): straight to the Head of Sales
        }

        return $rm->supervisor_id && $rm->supervisor?->is_active ? 'submitted' : $this->afterSupervisor($type);
    }

    /**
     * The Sales Admin (or an admin) fills a job order for the client's RM.
     */
    private function fillsForTheRm(string $type, User $user): bool
    {
        return $type === 'job_order' && ($user->isSalesAdmin() || $user->isAdmin());
    }

    /**
     * After the supervisor: a job order goes to the Sales Admin, everything else to the Head of Sales.
     */
    private function afterSupervisor(string $type): string
    {
        return $type === 'job_order' ? 'with_sales_admin' : 'supervisor_approved';
    }

    private function submitNote(SalesRequest $request, User $rm, ?string $comments): ?string
    {
        if ($request->status === 'submitted') {
            return $comments;
        }
        if ($this->fillsForTheRm($request->type, $rm)) {
            return trim('Filled in by '.$rm->name.' for '.($request->rm?->name ?? 'the client\'s RM').': sent to the Head of Sales. '.($comments ?? ''));
        }
        $to = $request->status === 'with_sales_admin' ? 'the Sales Admin' : 'the Head of Sales';
        $why = $rm->supervisor_id ? 'Supervisor not active' : 'No supervisor';

        return trim($why.': sent straight to '.$to.'. '.($comments ?? ''));
    }

    /**
     * May open the request and the documents filed with it (2026-12-09, the boss): whoever sees it in sales (the Head
     * of Sales and the Sales Admin see all), whoever decides it, the Head of Execution, and for job orders the
     * Execution Admin.
     */
    public function canView(User $user, SalesRequest $request): bool
    {
        return $user->isHeadOfOperations()
            || ($request->type === 'job_order' && $user->isExecutionAdmin())
            || $this->visibleTo($user)->whereKey($request->id)->exists()
            || $this->canAct($user, $request);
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
            'submitted' => $user->isAdmin() || ($request->submitter && $user->supervisesRm($request->submitter)),
            'with_sales_admin' => $user->isAdmin() || $user->isSalesAdmin(),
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
     * Requests this user can see: their own, their team's (supervisor), every one (Head of Sales, Sales Admin, admin).
     */
    public function visibleTo(User $user): Builder
    {
        $query = SalesRequest::query();

        return match (true) {
            $user->seesAllSales() => $query,
            $user->isSupervisor() => $query->where(fn ($q) => $q->whereIn('submitted_by', $team = [$user->id, ...$user->rms()->pluck('id')->all()])->orWhereIn('rm_id', $team)),
            // Their own, and the job orders the Sales Admin filled for their clients
            default => $query->where(fn ($q) => $q->where('submitted_by', $user->id)->orWhere('rm_id', $user->id)),
        };
    }

    /**
     * Approve, return or reject at the current level. Returning or rejecting needs a comment. The Sales Admin passes
     * a job order on or returns it; rejecting is for the supervisor and the Head of Sales.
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
        if ($action === 'reject' && $request->status === 'with_sales_admin') {
            throw ValidationException::withMessages(['action' => 'The Sales Admin passes a job order on or returns it to the RM; only the Head of Sales rejects it.']);
        }
        if ($action !== 'approve' && mb_strlen(trim((string) $comment)) < 5) {
            throw ValidationException::withMessages(['comment' => 'Give the reason.']);
        }

        DB::transaction(function () use ($request, $user, $action, $comment) {
            $level = match ($request->status) {
                'submitted' => 'supervisor',
                'with_sales_admin' => 'sales_admin',
                default => 'head_of_sales',
            };
            $for = $this->entitled($user, $request) ? null : $this->standingInFor($user, $request);
            $this->step($request, $level, $action, $user, ($for ? 'Standing in for '.$for->name.'. ' : '').$comment);

            $request->status = match (true) {
                $action === 'return' => 'returned',
                $action === 'reject' => 'rejected',
                $level === 'supervisor' => $this->afterSupervisor($request->type),
                $level === 'sales_admin' => 'supervisor_approved',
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
            if ($request->status === 'rejected') {
                $this->closeReturnedJobOrder($request, $user, (string) $comment);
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

        $request->update(['data' => $data, 'version' => $request->version + 1, 'status' => $this->firstLevel($request->type, $rm), 'submitted_at' => now()]);
        $this->step($request, 'rm', 'submit', $rm, $this->submitNote($request, $rm, $data['rm_comments'] ?? null));
        AuditLog::record('sales_request.resubmitted', $request, ['version' => $request->version]);
    }

    public function withdraw(SalesRequest $request, User $rm): void
    {
        if ($request->submitted_by !== $rm->id || ! in_array($request->status, [...SalesRequest::PENDING, 'returned'], true)) {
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

        // Rejected by the Head of Execution and approved again: the same job order (and number) goes back to them
        $jobOrder = $request->jobOrder()->rejectedByOperations()->first() ?? new JobOrder(['number' => JobOrder::nextNumber()]);
        $jobOrder->fill([
            'status_reason' => null,
            'assigned_at' => null,
            'execution_approved_at' => null,
            'execution_approved_by' => null,
            'sales_request_id' => $request->id,
            'opportunity_id' => $opportunity?->id,
            'state_corporation_id' => $request->state_corporation_id,
            'government_entity_id' => $request->government_entity_id,
            'lot' => (int) $data['lot'],
            'rm_id' => $request->rm_id ?? $request->submitted_by,
            'stage' => ExecutionPipeline::RECEIVED,
            'status' => 'in_progress',
            // Proposed automatically; the Execution Admin assigns it (or picks someone else) once the Head of Execution approves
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
            'note' => 'Job order approved by '.$approver->name.' for '.$client?->name.'. With the Head of Execution to approve.', 'created_at' => now(),
        ]);
        AuditLog::record('job_order.created', $jobOrder, ['number' => $jobOrder->number, 'client' => $client?->name, 'lot' => $jobOrder->lot]);

        if ($jobOrder->lot === 1 && ! $jobOrder->lso_id) {
            $this->recordLso($request, $jobOrder, $approver);
        }

        $opportunity?->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => SalesPipeline::WON], 'approval', 'Job order '.$jobOrder->number.' approved', $approver->id);
    }

    /**
     * The LSO the Sales Admin uploaded with a Lot 1 job order, recorded under the client's RM (2026-12-07): the existing
     * LSO with that reference, or a new one. Its payments and the RM's commission then work as before.
     */
    private function recordLso(SalesRequest $request, JobOrder $jobOrder, User $approver): void
    {
        $data = $request->data;
        $reference = trim((string) ($data['reference'] ?? ''));
        $lso = $reference === '' ? null : Lso::where('reference_number', $reference)->first();

        if (! $lso) {
            $document = $data['lso_document'] ?? null;
            if (! $document || ! isset($data['lso_amount'])) {
                return; // sent before the LSO moved to the job order: the Execution Manager registers it as before
            }
            $client = $request->client();
            $lso = Lso::create([
                'reference_number' => $reference, 'user_id' => $jobOrder->rm_id ?? $request->submitted_by, 'customer_name' => $client?->name ?? 'Client',
                ...app(ExecutionService::class)->clientColumns($client),
                'opportunity_id' => $jobOrder->opportunity_id, 'original_amount_minor' => (int) round(((float) $data['lso_amount']) * 100),
                'issue_date' => $data['reference_date'] ?? now()->toDateString(), 'document_path' => $document['path'],
                'document_original_filename' => $document['name'], 'document_mime' => $document['mime'] ?? null, 'created_by' => $request->submitted_by,
            ]);
            AuditLog::record('lso.created', $lso, ['reference' => $lso->reference_number, 'job_order' => $jobOrder->number, 'by' => $request->submitter?->name]);
        }

        $jobOrder->update(['lso_id' => $lso->id]);
        $jobOrder->history()->create(['to_stage' => $jobOrder->stage, 'to_status' => $jobOrder->status, 'user_id' => $approver->id, 'note' => 'LSO '.$lso->reference_number.' recorded with the job order.', 'created_at' => now()]);
    }

    /**
     * An approved cancellation: the job order stops, and its opportunity is open again at Closing.
     */
    /**
     * The Head of Sales rejects a job order the Head of Execution sent back (2026-12-09): it is closed for good, so it
     * leaves execution's lists. Returning it instead sends it to the Sales Admin to correct, keeping its number.
     */
    private function closeReturnedJobOrder(SalesRequest $request, User $approver, string $comment): void
    {
        $jobOrder = $request->type === 'job_order' ? $request->jobOrder : null;
        if ($jobOrder?->status !== 'returned_to_sales') {
            return;
        }

        $reason = 'Rejected by '.$approver->name.' (Head of Sales): '.$comment;
        $jobOrder->update(['status' => 'cancelled', 'status_reason' => $reason]);
        $jobOrder->history()->create(['to_stage' => $jobOrder->stage, 'to_status' => 'cancelled', 'user_id' => $approver->id, 'note' => $reason, 'created_at' => now()]);
        AuditLog::record('job_order.cancelled', $jobOrder, ['number' => $jobOrder->number, 'reason' => $reason]);
    }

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
