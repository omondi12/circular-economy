<?php

namespace App\Http\Controllers;

use App\Models\ExecutionPlan;
use App\Models\JobOrder;
use App\Models\JobOrderStageHistory;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ExecutionService;
use App\Support\ExecutionPipeline;
use App\Support\WasteCategories;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Execution work (2026-11-30, Prompt v2 phase E): the job order queue and each job order's page, where the Execution
 * Manager moves it through its stages, records collections and registers its order. The rules live in
 * ExecutionService.
 */
class ExecutionController extends Controller
{
    public function __construct(private readonly ExecutionService $service) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $filters = [
            'lot' => in_array($request->query('lot'), ['1', '2'], true) ? (int) $request->query('lot') : null,
            'status' => array_key_exists((string) $request->query('status'), ExecutionPipeline::STATUSES) ? (string) $request->query('status') : null,
            'manager_id' => ctype_digit((string) $request->query('manager_id')) ? (int) $request->query('manager_id') : null,
            'unassigned' => $request->boolean('unassigned'),
        ];

        $jobOrders = $this->service->visibleTo($user)
            ->with(['stateCorporation', 'governmentEntity', 'rm', 'executionManager'])->withCount('collections')
            ->when($filters['lot'], fn ($q, $v) => $q->where('lot', $v))
            ->when($filters['status'], fn ($q, $v) => $q->where('status', $v), fn ($q) => $q->open())
            ->when($filters['manager_id'], fn ($q, $v) => $q->where('execution_manager_id', $v))
            ->when($filters['unassigned'], fn ($q) => $q->whereNull('execution_manager_id'))
            ->orderBy('created_at')->get();

        return view('execution.index', [
            'plansToReview' => $this->service->canApprove($user) ? ExecutionPlan::where('status', 'submitted')->with(['jobOrder.stateCorporation', 'jobOrder.governmentEntity', 'submitter'])->orderBy('submitted_at')->get() : collect(),
            // The Head of Execution approves first (dashboard queue); the Execution Admin then assigns them here
            'toAccept' => $this->service->canAssign($user) ? JobOrder::awaitingAssignment()->with(['stateCorporation', 'governmentEntity', 'rm', 'executionManager', 'executionApprover'])->orderBy('execution_approved_at')->get() : collect(),
            'toApprove' => $this->service->canApprove($user) ? JobOrder::awaitingApproval()->with(['stateCorporation', 'governmentEntity', 'rm'])->orderBy('created_at')->get() : collect(),
            'jobOrders' => $jobOrders,
            'filters' => $filters,
            'managers' => User::whereIn('role', [User::ROLE_EXECUTION_MANAGER, User::ROLE_HEAD_OF_OPERATIONS])->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Request $request, JobOrder $jobOrder): View
    {
        $user = $request->user();
        abort_unless($this->service->visibleTo($user)->whereKey($jobOrder->id)->exists(), 403);
        $jobOrder->load(['executionPlan.submitter', 'executionPlan.reviewer', 'history.user', 'collections.lsoLot', 'lso', 'serviceOrder', 'rm', 'executionManager', 'opportunity', 'salesRequest', 'parent', 'runs']);

        return view('execution.show', [
            'jo' => $jobOrder,
            'client' => $jobOrder->client(),
            'canUpdate' => $this->service->canUpdate($user, $jobOrder),
            'canAssign' => $this->service->canAssign($user),
            'canApprove' => $this->service->canApprove($user),
            'managers' => User::whereIn('role', [User::ROLE_EXECUTION_MANAGER, User::ROLE_HEAD_OF_OPERATIONS])->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => WasteCategories::categoriesFor($jobOrder->lot),
            'lot' => $jobOrder->lot,
        ]);
    }

    public function assign(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate(['execution_manager_id' => ['required', 'integer', 'exists:users,id']]);
        $this->service->assign($jobOrder, User::findOrFail($data['execution_manager_id']), $request->user());

        return back()->with('status', 'Assigned.');
    }

    /**
     * The Head of Execution approves it; the Execution Admin then assigns it.
     */
    public function approve(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $this->service->approve($jobOrder, $request->user());

        return back()->with('status', $jobOrder->number.' approved. It is with the Execution Admin to assign.');
    }

    public function accept(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate(['execution_manager_id' => ['nullable', 'integer', 'exists:users,id']]);
        $this->service->accept($jobOrder, $request->user(), isset($data['execution_manager_id']) ? User::find($data['execution_manager_id']) : null);

        return back()->with('status', $jobOrder->number.' assigned to '.$jobOrder->fresh()->executionManager?->name.'.');
    }

    public function reject(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->service->reject($jobOrder, $request->user(), $data['reason']);

        return back()->with('status', $jobOrder->number.' rejected and sent back to the Head of Sales.');
    }

    public function advance(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000'], 'document' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,xls,xlsx,csv,doc,docx']]);
        $this->service->advance($jobOrder, $request->user(), $data['note'] ?? null, $request->file('document'));
        $jobOrder->refresh();

        return back()->with('status', $jobOrder->status === 'completed' ? 'Handed to Finance; the job order is complete.' : 'Moved to '.$jobOrder->stageLabel().'.');
    }

    public function status(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['on_hold', 'in_progress', 'returned_to_sales'])], 'reason' => ['required', 'string', 'max:1000']]);
        $this->service->setStatus($jobOrder, $data['status'], $request->user(), $data['reason']);

        return back()->with('status', ExecutionPipeline::STATUSES[$data['status']].'.');
    }

    public function nextRun(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $run = $this->service->startNextRun($jobOrder, $request->user());

        return redirect()->route('execution.show', $run)->with('status', 'Run '.$run->run.' started.');
    }

    /**
     * Ask to cancel the job order: its RM, its Execution Manager or the Head of Execution; the supervisor and the Head
     * of Sales approve (2026-11-30, the boss).
     */
    public function requestCancellation(Request $request, JobOrder $jobOrder, ApprovalService $approvals): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isAdmin() || $jobOrder->rm_id === $user->id || $this->service->canAssign($user) || $jobOrder->execution_manager_id === $user->id, 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:10', 'max:1000']]);
        $client = $jobOrder->client();
        abort_unless($client !== null, 404);

        $salesRequest = $approvals->submit('job_order_cancel', $client, $jobOrder->opportunity, [
            'job_order_id' => $jobOrder->id, 'job_order_number' => $jobOrder->number, 'reason' => $data['reason'], 'rm_comments' => $data['reason'],
        ], $user);

        return redirect()->route('approvals.show', $salesRequest)->with('status', 'Cancellation sent for approval.');
    }

    /**
     * The Execution Manager saves the execution plan; it goes to the Head of Execution (2026-12-03, the boss).
     */
    public function savePlan(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'collaborators' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'milestones' => ['nullable', 'array', 'max:'.ExecutionPlan::MAX_MILESTONES],
            'milestones.*.title' => ['nullable', 'string', 'max:255'],
            'milestones.*.due_date' => ['nullable', 'date'],
        ], ['end_date.after_or_equal' => 'The end date cannot be before the start date.']);
        $this->service->savePlan($jobOrder, $data, $request->user());

        return back()->with('status', 'Execution plan saved and sent to the Head of Execution.');
    }

    public function reviewPlan(Request $request, ExecutionPlan $plan): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'return'])], 'comment' => ['nullable', 'string', 'max:2000']]);
        $this->service->reviewPlan($plan, $request->user(), $data['action'], $data['comment'] ?? null);

        return back()->with('status', $data['action'] === 'approve' ? 'Execution plan approved.' : 'Execution plan returned to the Execution Manager.');
    }

    public function registerOrder(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:150'],
            'order_date' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['nullable', 'integer', 'min:1'],
            'document' => ['nullable', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp'],
        ]);
        $this->service->registerOrder($jobOrder, $data, $request->file('document'), $request->user());

        return back()->with('status', 'Order registered.');
    }

    public function auctionValue(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate(['value' => ['required', 'integer', 'min:1']]);
        $this->service->setAuctionValue($jobOrder, (int) $data['value'], $request->user());

        return back()->with('status', 'Auction value recorded.');
    }

    public function storeCollection(Request $request, JobOrder $jobOrder): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string'],
            'subcategory' => ['nullable', 'string'],
            'unit' => ['required', 'string'],
            'quantity' => ['required', 'numeric', 'min:0.01'],
            'collection_date' => ['required', 'date', 'before_or_equal:today'],
            'contact_person_name' => ['required', 'string', 'max:255'],
            'contact_person_number' => ['required', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
        $this->service->recordCollection($jobOrder, $data, $request->user());

        return back()->with('status', 'Collection recorded.');
    }

    public function document(Request $request, JobOrderStageHistory $entry): StreamedResponse
    {
        $jobOrder = JobOrder::findOrFail($entry->job_order_id);
        abort_unless($this->service->visibleTo($request->user())->whereKey($jobOrder->id)->exists(), 403);
        abort_unless($entry->document_path && Storage::disk('local')->exists($entry->document_path), 404);

        return Storage::disk('local')->response($entry->document_path, $entry->document_original_filename);
    }
}
