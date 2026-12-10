<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Collection;
use App\Models\ExecutionPlan;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\Lso;
use App\Models\LsoLot;
use App\Models\ServiceOrder;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\ExecutionPipeline;
use App\Support\SalesPipeline;
use App\Support\WasteCategories;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Execution of approved job orders (2026-11-30, Prompt v2 section 8), owned by the Head of Execution and the
 * Execution Managers. Collections are recorded here now, by the Execution Manager, still credited to the job order's
 * RM. A Lot 1 LSO is registered at value 0 and the auction sets its value.
 */
class ExecutionService
{
    public function __construct(private readonly LotPricingService $pricing) {}

    /**
     * Job orders a user sees: an Execution Manager their own and unassigned ones; the Head of Execution, the Head of
     * Sales and admins every one; an RM or supervisor their own clients' (read only).
     */
    public function visibleTo(User $user): Builder
    {
        $query = JobOrder::query();

        return match (true) {
            $user->isAdmin() || $user->isHeadOfOperations() || $user->isExecutionAdmin() || $user->isOfficeAdmin() || $user->isFinanceOfficer() => $query,
            $user->seesAllSales() => $query->whereNotNull('opportunity_id'), // the job orders their sales produced, read only
            $user->isExecutionManager() => $query->where('execution_manager_id', $user->id)->whereNotNull('accepted_at'),
            $user->isSupervisor() => $query->whereIn('rm_id', [$user->id, ...$user->rms()->pluck('id')->all()]),
            default => $query->where('rm_id', $user->id),
        };
    }

    /**
     * May update this job order: its Execution Manager, the Head of Execution, an admin.
     */
    public function canUpdate(User $user, JobOrder $jobOrder): bool
    {
        if (! $jobOrder->isAccepted()) {
            return false; // approved by the Head of Execution and assigned first
        }

        return $user->isAdmin() || $user->isHeadOfOperations() || $user->isExecutionAdmin() || ($user->isExecutionManager() && $jobOrder->execution_manager_id === $user->id);
    }

    /**
     * The Head of Execution approves a job order the Head of Sales approved (2026-12-07, the boss): it then waits for
     * the Execution Admin to assign its Execution Manager.
     *
     * @throws ValidationException
     */
    public function approve(JobOrder $jobOrder, User $actor): void
    {
        $this->authorize($this->canApprove($actor), 'Only the Head of Execution or an admin approves job orders for execution.');
        if ($jobOrder->isExecutionApproved() || $jobOrder->isAccepted() || ! $jobOrder->isOpen()) {
            throw ValidationException::withMessages(['execution_manager_id' => 'This job order is no longer waiting for approval.']);
        }

        $jobOrder->update(['execution_approved_at' => now(), 'execution_approved_by' => $actor->id]);
        $this->history($jobOrder, $jobOrder->stage, $jobOrder->status, $actor, 'Approved for execution by '.$actor->name.'. With the Execution Admin to assign the Execution Manager.');
        AuditLog::record('job_order.execution_approved', $jobOrder, ['number' => $jobOrder->number]);
    }

    /**
     * The Execution Admin assigns a job order the Head of Execution approved to the proposed Execution Manager, or to
     * another one, and it goes into execution (2026-12-07, the boss). The Head of Execution or an admin may also do it
     * for one they have not approved yet: that approves it too.
     */
    public function accept(JobOrder $jobOrder, User $actor, ?User $manager = null): void
    {
        $this->authorize($this->canAssign($actor), 'Only the Execution Admin, the Head of Execution or an admin assigns job orders.');
        if ($jobOrder->isAccepted() || ! $jobOrder->isOpen()) {
            throw ValidationException::withMessages(['execution_manager_id' => 'This job order is no longer waiting to be assigned.']);
        }
        if (! $jobOrder->isExecutionApproved() && ! $this->canApprove($actor)) {
            throw ValidationException::withMessages(['execution_manager_id' => 'The Head of Execution has not approved this job order yet.']);
        }

        // Approved without choosing (2026-12-07, the boss): the proposed Execution Manager if still active, otherwise
        // the one with the fewest open job orders now
        $proposed = $jobOrder->executionManager?->is_active ? $jobOrder->executionManager : null;
        $manager ??= $proposed ?? JobOrder::proposeManager();
        if (! $manager || (! $manager->isExecutionManager() && ! $manager->isHeadOfOperations())) {
            throw ValidationException::withMessages(['execution_manager_id' => 'There is no active Execution Manager to assign it to: add one in Team Accounts first.']);
        }

        $approvedNow = ! $jobOrder->isExecutionApproved();
        $jobOrder->update([
            'execution_manager_id' => $manager->id, 'assigned_at' => now(), 'accepted_at' => now(), 'accepted_by' => $actor->id,
            ...($approvedNow ? ['execution_approved_at' => now(), 'execution_approved_by' => $actor->id] : []),
        ]);
        $this->history($jobOrder, $jobOrder->stage, $jobOrder->status, $actor, ($approvedNow ? 'Approved by '.$actor->name.' and assigned' : 'Assigned by '.$actor->name).' to '.$manager->name);
        AuditLog::record('job_order.accepted', $jobOrder, ['number' => $jobOrder->number, 'manager' => $manager->name]);
    }

    /**
     * The Head of Execution rejects a job order not yet in execution (2026-12-07, the boss), with the reason. It goes
     * back to the Head of Sales: the request waits for their decision again and the opportunity is open at Closing. If
     * the Head of Sales approves it again, the same job order comes back here (ApprovalService::createJobOrder).
     *
     * @throws ValidationException
     */
    public function reject(JobOrder $jobOrder, User $actor, string $reason): void
    {
        $this->authorize($this->canApprove($actor), 'Only the Head of Execution or an admin rejects job orders.');
        if ($jobOrder->isAccepted() || ! $jobOrder->isOpen()) {
            throw ValidationException::withMessages(['reason' => 'This job order is no longer waiting for approval.']);
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give the reason.']);
        }

        DB::transaction(function () use ($jobOrder, $actor, $reason) {
            $jobOrder->update(['status' => 'returned_to_sales', 'status_reason' => $reason, 'execution_manager_id' => null, 'assigned_at' => null, 'execution_approved_at' => null, 'execution_approved_by' => null]);
            $this->history($jobOrder, $jobOrder->stage, 'returned_to_sales', $actor, 'Rejected by '.$actor->name.' and sent back to the Head of Sales: '.$reason);
            AuditLog::record('job_order.rejected', $jobOrder, ['number' => $jobOrder->number, 'reason' => $reason]);

            if ($request = $jobOrder->salesRequest) {
                $request->update(['status' => 'supervisor_approved', 'decided_at' => null]);
                $request->steps()->create([
                    'level' => 'head_of_operations', 'action' => 'reject', 'user_id' => $actor->id,
                    'comment' => 'Job order '.$jobOrder->number.' rejected by the Head of Execution: '.$reason, 'version' => $request->version, 'created_at' => now(),
                ]);
            }
            $jobOrder->opportunity?->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => null], 'system', 'Job order '.$jobOrder->number.' rejected by the Head of Execution: '.$reason, $actor->id);
        });
    }

    /**
     * The Head of Execution' approval queue and its figures: job orders waiting for approval, approved, rejected and
     * still with the Head of Sales, and the execution plans the Execution Managers sent.
     *
     * @return array{queue: \Illuminate\Support\Collection<int, JobOrder>, to_assign: \Illuminate\Support\Collection<int, JobOrder>, managers: \Illuminate\Support\Collection<int, User>, approved: int, pending: int, rejected: int, plans: int, plans_to_review: int, plans_approved: int}
     */
    public function approvalSummary(): array
    {
        $plans = ExecutionPlan::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'queue' => JobOrder::awaitingApproval()->with(['stateCorporation', 'governmentEntity', 'rm', 'executionManager'])->orderBy('created_at')->get(),
            'managers' => User::whereIn('role', [User::ROLE_EXECUTION_MANAGER, User::ROLE_HEAD_OF_OPERATIONS])->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'to_assign' => JobOrder::awaitingAssignment()->with(['stateCorporation', 'governmentEntity', 'rm', 'executionManager', 'executionApprover'])->orderBy('execution_approved_at')->get(),
            'approved' => JobOrder::whereNotNull('accepted_at')->count(),
            'pending' => JobOrder::awaitingApproval()->count(),
            'rejected' => JobOrder::rejectedByOperations()->count(),
            'plans' => (int) $plans->sum(),
            'plans_to_review' => (int) ($plans['submitted'] ?? 0),
            'plans_approved' => (int) ($plans['approved'] ?? 0),
        ];
    }

    /**
     * Approves or rejects job orders for execution, and reviews execution plans: the Head of Execution, an admin.
     */
    public function canApprove(User $user): bool
    {
        return $user->isAdmin() || $user->isHeadOfOperations();
    }

    /**
     * Assigns (and reassigns) Execution Managers: the Execution Admin, the Head of Execution, an admin.
     */
    public function canAssign(User $user): bool
    {
        return $this->canApprove($user) || $user->isExecutionAdmin();
    }

    public function assign(JobOrder $jobOrder, User $manager, User $actor): void
    {
        $this->authorize($this->canAssign($actor), 'Only the Execution Admin, the Head of Execution or an admin assigns job orders.');
        if (! $manager->isExecutionManager() && ! $manager->isHeadOfOperations()) {
            throw ValidationException::withMessages(['execution_manager_id' => 'Choose an Execution Manager.']);
        }

        if (! $jobOrder->isAccepted()) {
            $this->accept($jobOrder, $actor, $manager);

            return;
        }
        $jobOrder->update(['execution_manager_id' => $manager->id, 'assigned_at' => now()]);
        $this->history($jobOrder, $jobOrder->stage, $jobOrder->status, $actor, 'Reassigned to '.$manager->name);
        AuditLog::record('job_order.assigned', $jobOrder, ['number' => $jobOrder->number, 'manager' => $manager->name]);
    }

    /**
     * Move to the next stage once the current stage's requirement is met. Moving into the Finance handoff completes
     * the job order.
     *
     * @throws ValidationException
     */
    public function advance(JobOrder $jobOrder, User $actor, ?string $note, ?UploadedFile $document = null): void
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager or the Head of Execution updates it.');
        if ($jobOrder->status !== 'in_progress') {
            throw ValidationException::withMessages(['stage' => 'The job order is '.strtolower($jobOrder->statusLabel()).'.']);
        }

        $next = ExecutionPipeline::next($jobOrder->lot, $jobOrder->stage);
        if ($next === null) {
            throw ValidationException::withMessages(['stage' => 'This is the last stage.']);
        }

        $requirement = ExecutionPipeline::EXIT_REQUIREMENTS[$jobOrder->stage] ?? null;
        $met = match ($requirement) {
            'document' => $document !== null || $jobOrder->history()->where('to_stage', $jobOrder->stage)->whereNotNull('document_path')->exists(),
            'note' => mb_strlen(trim((string) $note)) >= 10,
            'order' => $jobOrder->lso_id !== null || $jobOrder->service_order_id !== null,
            'value' => $jobOrder->value_minor > 0,
            'collections' => $jobOrder->collections()->exists(),
            default => true,
        };
        if (! $met) {
            throw ValidationException::withMessages(['stage' => ExecutionPipeline::REQUIREMENT_LABELS[$requirement]]);
        }

        $completes = $next === ExecutionPipeline::FINANCE_HANDOFF;
        $from = $jobOrder->stage;
        $jobOrder->update([
            'stage' => $next,
            'stage_changed_at' => now(),
            'status' => $completes ? 'completed' : 'in_progress',
            'completed_at' => $completes ? now() : null,
        ]);
        $this->history($jobOrder, $next, $jobOrder->status, $actor, $note, $document, $from);
        AuditLog::record('job_order.moved', $jobOrder, ['number' => $jobOrder->number, 'to' => $next, 'note' => $note]);
    }

    /**
     * Put on hold, resume, cancel or return to Sales, with a reason. Returned to Sales reopens the opportunity.
     *
     * @throws ValidationException
     */
    public function setStatus(JobOrder $jobOrder, string $status, User $actor, string $reason): void
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager or the Head of Execution updates it.');
        // Cancelling goes through approval (requestCancellation), not here
        $allowed = ['on_hold', 'in_progress', 'returned_to_sales'];
        if (! in_array($status, $allowed, true) || ! $jobOrder->isOpen() || $status === $jobOrder->status) {
            throw ValidationException::withMessages(['status' => 'That change is not possible now.']);
        }
        if (mb_strlen(trim($reason)) < 5) {
            throw ValidationException::withMessages(['reason' => 'Give the reason.']);
        }

        DB::transaction(function () use ($jobOrder, $status, $actor, $reason) {
            $jobOrder->update(['status' => $status, 'status_reason' => $reason]);
            $this->history($jobOrder, $jobOrder->stage, $status, $actor, $reason);
            AuditLog::record('job_order.status', $jobOrder, ['number' => $jobOrder->number, 'status' => $status, 'reason' => $reason]);

            if ($status === 'returned_to_sales' && $jobOrder->opportunity) {
                $jobOrder->opportunity->moveTo(['stage' => SalesPipeline::CLOSING, 'outcome' => null], 'system', 'Returned by Execution: '.$reason, $actor->id);
            }
        });
    }

    /**
     * The next run of a recurring job order (Prompt v2 section 8): once a run is complete, the same order starts again
     * at "Job order received" with the same details, the same Execution Manager and the next run number.
     */
    public function startNextRun(JobOrder $jobOrder, User $actor): JobOrder
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager or the Head of Execution updates it.');
        $first = $jobOrder->parent ?? $jobOrder;
        $latest = $first->runs()->orderByDesc('run')->first() ?? $first;
        if ($latest->status !== 'completed') {
            throw ValidationException::withMessages(['run' => 'Finish run '.$latest->run.' first.']);
        }

        return DB::transaction(function () use ($first, $latest, $actor) {
            $run = $latest->replicate(['number', 'stage', 'status', 'status_reason', 'completed_at', 'stage_changed_at', 'assigned_at', 'accepted_at', 'accepted_by', 'parent_id', 'run', 'legacy']);
            $run->fill([
                'accepted_at' => now(),
                'accepted_by' => $actor->id,
                'number' => $first->number.'-R'.($latest->run + 1),
                'parent_id' => $first->id,
                'run' => $latest->run + 1,
                'stage' => ExecutionPipeline::RECEIVED,
                'status' => 'in_progress',
                'assigned_at' => $latest->execution_manager_id ? now() : null,
                'stage_changed_at' => now(),
            ])->save();
            $this->history($run, ExecutionPipeline::RECEIVED, 'in_progress', $actor, 'Run '.$run->run.' of '.$first->number);
            AuditLog::record('job_order.run_started', $run, ['number' => $run->number, 'run' => $run->run]);

            return $run;
        });
    }

    /**
     * Register the client's order: a Lot 1 LSO (value 0 until the auction) or a Lot 2 service order. An existing LSO
     * with the same reference is linked instead of duplicated.
     *
     * @param  array{reference: string, order_date: string, amount?: ?int}  $data
     */
    public function registerOrder(JobOrder $jobOrder, array $data, ?UploadedFile $document, User $actor): void
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager or the Head of Execution updates it.');
        if ($jobOrder->lso_id || $jobOrder->service_order_id) {
            throw ValidationException::withMessages(['reference' => 'The order is already registered.']);
        }

        $client = $jobOrder->client();
        $ids = $this->clientColumns($client);

        DB::transaction(function () use ($jobOrder, $data, $document, $actor, $client, $ids) {
            if ($jobOrder->lot === 1) {
                $lso = Lso::where('reference_number', $data['reference'])->first();
                if (! $lso) {
                    if (! $document) {
                        throw ValidationException::withMessages(['document' => 'Upload the LSO document.']);
                    }
                    $lso = Lso::create([
                        'reference_number' => $data['reference'], 'user_id' => $jobOrder->rm_id ?? $actor->id, 'customer_name' => $client?->name ?? 'Client',
                        'state_corporation_id' => $ids['state_corporation_id'], 'ministry_id' => $ids['ministry_id'], 'state_department_id' => $ids['state_department_id'],
                        'institution_id' => $ids['institution_id'], 'opportunity_id' => $jobOrder->opportunity_id, 'original_amount_minor' => 0,
                        'issue_date' => $data['order_date'], 'document_path' => $document->store('lso-documents', 'local'),
                        'document_original_filename' => $document->getClientOriginalName(), 'document_mime' => $document->getClientMimeType(), 'created_by' => $actor->id,
                    ]);
                }
                $jobOrder->update(['lso_id' => $lso->id]);
                $what = 'LSO '.$lso->reference_number;
            } else {
                if (! $document) {
                    throw ValidationException::withMessages(['document' => 'Upload the service order document.']);
                }
                $order = ServiceOrder::create([
                    'reference_number' => $data['reference'], 'customer_name' => $client?->name ?? 'Client', 'opportunity_id' => $jobOrder->opportunity_id,
                    'user_id' => $jobOrder->rm_id ?? $actor->id, 'order_date' => $data['order_date'],
                    'amount_minor' => isset($data['amount']) ? $data['amount'] * 100 : ($jobOrder->value_minor ?: null),
                    'document_path' => $document->store('service-orders', 'local'), 'document_original_filename' => $document->getClientOriginalName(),
                    'document_mime' => $document->getClientMimeType(), 'created_by' => $actor->id,
                ]);
                $jobOrder->update(['service_order_id' => $order->id]);
                $what = 'Service order '.$order->reference_number;
            }

            $this->history($jobOrder, $jobOrder->stage, $jobOrder->status, $actor, $what.' registered');
            AuditLog::record('job_order.order_registered', $jobOrder, ['number' => $jobOrder->number, 'order' => $what]);
        });
    }

    /**
     * The sale value the auction reached (Lot 1): set on the job order and its LSO.
     */
    public function setAuctionValue(JobOrder $jobOrder, int $kes, User $actor): void
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager or the Head of Execution updates it.');
        if ($jobOrder->lot !== 1 || ! $jobOrder->lso) {
            throw ValidationException::withMessages(['value' => 'Register the LSO first; the auction value is for Lot 1.']);
        }
        if ($kes < 1) {
            throw ValidationException::withMessages(['value' => 'Enter the value the auction reached.']);
        }

        $jobOrder->update(['value_minor' => $kes * 100]);
        $jobOrder->lso->update(['original_amount_minor' => $kes * 100, 'updated_by' => $actor->id]);
        $this->history($jobOrder, $jobOrder->stage, $jobOrder->status, $actor, 'Auction value KES '.number_format($kes));
        AuditLog::record('job_order.auction_value', $jobOrder, ['number' => $jobOrder->number, 'value' => $kes]);
    }

    /**
     * A collection of materials, recorded by the Execution Manager against the job order and credited to its RM. A
     * Lot 2 collection is priced at the contract rate and waits for Finance to confirm its revenue.
     *
     * @param  array{category: string, subcategory?: ?string, unit: string, quantity: float|string, collection_date: string, contact_person_name: string, contact_person_number: string, description?: ?string}  $data
     */
    public function recordCollection(JobOrder $jobOrder, array $data, User $actor): Collection
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager or the Head of Execution updates it.');
        $lot = $jobOrder->lot;
        $subcategory = WasteCategories::hasSubcategories($lot) ? ($data['subcategory'] ?? null) : null;

        if (! WasteCategories::isValidCategory($lot, $data['category'])) {
            throw ValidationException::withMessages(['category' => 'Choose a category of the job order\'s lot.']);
        }
        if (WasteCategories::hasSubcategories($lot) && ! WasteCategories::isValidSubcategory($lot, $data['category'], $subcategory)) {
            throw ValidationException::withMessages(['subcategory' => 'Choose a subcategory of that category.']);
        }
        if (! WasteCategories::isValidUnit($lot, $data['category'], $subcategory, $data['unit'])) {
            throw ValidationException::withMessages(['unit' => 'Choose a unit valid for that category.']);
        }
        if (! $jobOrder->isOpen()) {
            throw ValidationException::withMessages(['category' => 'The job order is '.strtolower($jobOrder->statusLabel()).'.']);
        }

        $client = $jobOrder->client();
        $rm = $jobOrder->rm;

        return DB::transaction(function () use ($jobOrder, $data, $actor, $client, $rm, $lot, $subcategory) {
            $collection = Collection::create([
                ...$this->clientColumns($client),
                'entity_type' => $client instanceof StateCorporation ? 'client' : 'ministry',
                'entity_name' => $client?->name ?? 'Client',
                'contact_person_name' => $data['contact_person_name'],
                'contact_person_number' => $data['contact_person_number'],
                'lot' => $lot,
                'category' => $data['category'],
                'subcategory' => $subcategory,
                'unit' => $data['unit'],
                'quantity' => $data['quantity'],
                'description' => $data['description'] ?? null,
                'collection_date' => $data['collection_date'],
                'user_id' => $rm?->id ?? $actor->id,
                'relationship_manager' => $rm?->name,
                'collected_by' => $actor->name,
                'recorded_by' => $actor->id,
                'job_order_id' => $jobOrder->id,
                'lso_id' => $jobOrder->lso_id,
                'service_order_id' => $jobOrder->service_order_id,
            ]);

            if ($lot === WasteCategories::LOT_DISPOSAL) {
                $charge = $this->pricing->calculateLot2ChargeMinor($collection->category, $collection->unit, (float) $collection->quantity);
                $bucket = $this->pricing->contractBucketFor($collection->category);
                LsoLot::create([
                    'collection_id' => $collection->id,
                    'rate_minor' => $charge !== null && $bucket ? $this->pricing->rateMinorFor($bucket) : null,
                    'expected_revenue_minor' => $charge,
                    'status' => LsoLot::STATUS_PENDING,
                ]);
            } else {
                LsoLot::create(['collection_id' => $collection->id]);
            }

            AuditLog::record('collection.created', $collection, ['job_order' => $jobOrder->number, 'quantity' => $collection->quantity, 'unit' => $collection->unit, 'recorded_by' => $actor->name]);

            return $collection;
        });
    }

    /**
     * The client columns a collection or LSO carries.
     *
     * @return array{state_corporation_id: ?int, ministry_id: ?int, state_department_id: ?int, institution_id: ?int}
     */
    public function clientColumns(StateCorporation|GovernmentEntity|null $client): array
    {
        $columns = ['state_corporation_id' => null, 'ministry_id' => null, 'state_department_id' => null, 'institution_id' => null];

        if ($client instanceof StateCorporation) {
            $department = $client->stateDepartmentEntity();

            return ['state_corporation_id' => $client->id, 'state_department_id' => $department?->id, 'ministry_id' => $department?->parent_id] + $columns;
        }
        if ($client instanceof GovernmentEntity) {
            $chain = collect([$client, $client->parent, $client->parent?->parent])->filter();
            foreach ($chain as $entity) {
                match ((int) $entity->level) {
                    GovernmentEntity::LEVEL_MINISTRY => $columns['ministry_id'] = $entity->id,
                    GovernmentEntity::LEVEL_STATE_DEPARTMENT => $columns['state_department_id'] = $entity->id,
                    default => $columns['institution_id'] = $entity->id,
                };
            }
        }

        return $columns;
    }

    private function history(JobOrder $jobOrder, string $stage, string $status, User $actor, ?string $note, ?UploadedFile $document = null, ?string $from = null): void
    {
        $jobOrder->history()->create([
            'from_stage' => $from,
            'to_stage' => $stage,
            'from_status' => null,
            'to_status' => $status,
            'user_id' => $actor->id,
            'note' => $note,
            'document_path' => $document?->store('job-order-documents', 'local'),
            'document_original_filename' => $document?->getClientOriginalName(),
            'created_at' => now(),
        ]);
    }

    /**
     * The Execution Manager saves the job order's execution plan (2026-12-03, the boss); it goes to the Head of
     * Operations. Saving it again (after a return, or to change an approved plan) sends it back for review.
     *
     * @param  array{start_date: string, end_date: string, collaborators?: ?string, notes?: ?string, milestones?: list<array{title?: ?string, due_date?: ?string}>}  $data
     */
    public function savePlan(JobOrder $jobOrder, array $data, User $actor): ExecutionPlan
    {
        $this->authorize($this->canUpdate($actor, $jobOrder), 'Only the job order\'s Execution Manager plans it.');
        if (! $jobOrder->isOpen()) {
            throw ValidationException::withMessages(['start_date' => 'This job order is closed.']);
        }

        $milestones = collect($data['milestones'] ?? [])
            ->map(fn (array $m) => ['title' => trim((string) ($m['title'] ?? '')), 'due_date' => ($m['due_date'] ?? null) ?: null])
            ->filter(fn (array $m) => $m['title'] !== '')
            ->take(ExecutionPlan::MAX_MILESTONES)->values()->all();

        $plan = ExecutionPlan::updateOrCreate(['job_order_id' => $jobOrder->id], [
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'collaborators' => trim((string) ($data['collaborators'] ?? '')) ?: null,
            'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
            'milestones' => $milestones,
            'status' => 'submitted',
            'submitted_by' => $actor->id,
            'submitted_at' => now(),
            'reviewed_by' => null,
            'reviewed_at' => null,
            'review_comment' => null,
        ]);

        AuditLog::record($plan->wasRecentlyCreated ? 'execution_plan.submitted' : 'execution_plan.resubmitted', $jobOrder, [
            'number' => $jobOrder->number, 'start' => $data['start_date'], 'end' => $data['end_date'], 'milestones' => count($milestones),
        ]);

        return $plan;
    }

    /**
     * The Head of Execution approves the plan or returns it with a comment.
     */
    public function reviewPlan(ExecutionPlan $plan, User $actor, string $action, ?string $comment): void
    {
        $this->authorize($this->canApprove($actor), 'Only the Head of Execution reviews execution plans.');
        if (! $plan->isPending()) {
            throw ValidationException::withMessages(['action' => 'This plan has already been reviewed.']);
        }
        if ($action === 'return' && trim((string) $comment) === '') {
            throw ValidationException::withMessages(['comment' => 'Say what needs to change.']);
        }

        $plan->update([
            'status' => $action === 'approve' ? 'approved' : 'returned',
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_comment' => trim((string) $comment) ?: null,
        ]);
        AuditLog::record('execution_plan.'.($action === 'approve' ? 'approved' : 'returned'), $plan->jobOrder, ['number' => $plan->jobOrder->number, 'comment' => $plan->review_comment]);
    }

    private function authorize(bool $allowed, string $message): void
    {
        abort_unless($allowed, 403, $message);
    }
}
