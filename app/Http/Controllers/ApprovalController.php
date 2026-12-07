<?php

namespace App\Http\Controllers;

use App\Models\ApprovalDelegate;
use App\Models\AuditLog;
use App\Models\Opportunity;
use App\Models\SalesRequest;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\OpportunityService;
use App\Support\SalesPipeline;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Job Order, Account Closing and Delete requests and the approval inbox (2026-11-30, Prompt v2 phase D). The RM
 * fills the form from an opportunity; the supervisor and then the Head of Sales decide (ApprovalService).
 */
class ApprovalController extends Controller
{
    public function __construct(private readonly ApprovalService $approvals, private readonly OpportunityService $opportunities) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $requests = $this->approvals->visibleTo($user)->with(['submitter', 'stateCorporation', 'governmentEntity', 'steps'])->latest()->limit(200)->get();

        return view('approvals.index', [
            'mine' => SalesRequest::pending()->with(['submitter', 'stateCorporation', 'governmentEntity', 'steps'])->latest()->get()
                ->filter(fn (SalesRequest $r) => $this->approvals->canAct($user, $r)),
            'requests' => $requests,
            'delegates' => $user->isAdmin() ? ApprovalDelegate::with(['user', 'delegate'])->whereDate('ends_on', '>=', today())->orderBy('starts_on')->get() : collect(),
            'approvers' => $user->isAdmin() ? User::whereIn('role', [User::ROLE_SUPERVISOR, User::ROLE_SALES_ADMIN, User::ROLE_HEAD_OF_SALES])->where('is_active', true)->orderBy('name')->get(['id', 'name', 'role']) : collect(),
            'staff' => $user->isAdmin() ? User::whereIn('role', [User::ROLE_SUPERVISOR, User::ROLE_HEAD_OF_SALES, User::ROLE_ADMIN])->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    /**
     * An admin names a stand-in for a supervisor or the Head of Sales for a period.
     */
    public function storeDelegate(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'delegate_id' => ['required', 'integer', 'exists:users,id', 'different:user_id'],
            'starts_on' => ['required', 'date'],
            'ends_on' => ['required', 'date', 'after_or_equal:starts_on'],
        ]);
        $delegate = ApprovalDelegate::create([...$data, 'created_by' => $request->user()->id]);
        AuditLog::record('approval_delegate.created', $delegate, ['for' => $delegate->user->name, 'delegate' => $delegate->delegate->name, 'from' => $data['starts_on'], 'to' => $data['ends_on']]);

        return back()->with('status', $delegate->delegate->name.' stands in for '.$delegate->user->name.'.');
    }

    public function destroyDelegate(Request $request, ApprovalDelegate $delegate): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        AuditLog::record('approval_delegate.removed', $delegate, ['for' => $delegate->user?->name, 'delegate' => $delegate->delegate?->name]);
        $delegate->delete();

        return back()->with('status', 'Stand-in removed.');
    }

    public function create(Request $request): View
    {
        [$type, $opportunity] = $this->target($request, (string) $request->query('type'), (int) $request->query('opportunity'));

        return view('approvals.create', ['type' => $type, 'opportunity' => $opportunity, 'client' => $opportunity->client(), 'data' => []]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$type, $opportunity] = $this->target($request, (string) $request->input('type'), (int) $request->input('opportunity_id'));
        $data = $this->validated($request, $type, $opportunity);

        $salesRequest = $this->approvals->submit($type, $opportunity->client(), $opportunity, $data, $request->user());

        return redirect()->route('approvals.show', $salesRequest)->with('status', SalesRequest::TYPES[$type].' sent for approval.');
    }

    public function show(Request $request, SalesRequest $salesRequest): View
    {
        $user = $request->user();
        abort_unless($this->approvals->visibleTo($user)->whereKey($salesRequest->id)->exists() || $user->isHeadOfOperations() || $this->approvals->canAct($user, $salesRequest), 403);
        $salesRequest->load(['steps.user', 'submitter.supervisor', 'opportunity', 'jobOrder']);

        return view('approvals.show', [
            'r' => $salesRequest,
            'client' => $salesRequest->client(),
            'canAct' => $this->approvals->canAct($user, $salesRequest),
            'isSubmitter' => $salesRequest->submitted_by === $user->id,
        ]);
    }

    public function act(Request $request, SalesRequest $salesRequest): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['approve', 'return', 'reject'])], 'comment' => ['nullable', 'string', 'max:2000']]);
        $this->approvals->act($salesRequest, $request->user(), $data['action'], $data['comment'] ?? null);

        return redirect()->route('approvals.show', $salesRequest)->with('status', match ($data['action']) {
            'approve' => $salesRequest->fresh()->status === 'approved' ? 'Approved.' : 'Approved and sent to the Head of Sales.',
            'return' => 'Returned to the RM.',
            default => 'Rejected.',
        });
    }

    public function resubmit(Request $request, SalesRequest $salesRequest): RedirectResponse
    {
        $opportunity = $salesRequest->opportunity;
        abort_unless($opportunity !== null, 404);
        $data = $this->validated($request, $salesRequest->type, $opportunity, $salesRequest->data);
        $this->approvals->resubmit($salesRequest, $data, $request->user());

        return redirect()->route('approvals.show', $salesRequest)->with('status', 'Sent again for approval.');
    }

    public function withdraw(Request $request, SalesRequest $salesRequest): RedirectResponse
    {
        $this->approvals->withdraw($salesRequest, $request->user());

        return redirect()->route('approvals.show', $salesRequest)->with('status', 'Withdrawn.');
    }

    public function attachment(Request $request, SalesRequest $salesRequest, int $index = 0): StreamedResponse
    {
        abort_unless($this->approvals->visibleTo($request->user())->whereKey($salesRequest->id)->exists() || $request->user()->isHeadOfOperations() || $request->user()->isExecutionManager() || $this->approvals->canAct($request->user(), $salesRequest), 403);
        $file = ($salesRequest->data['attachments'] ?? [])[$index] ?? (isset($salesRequest->data['attachment_path']) && $index === 0 ? ['path' => $salesRequest->data['attachment_path'], 'name' => $salesRequest->data['attachment_name'] ?? 'attachment'] : null);
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->response($file['path'], $file['name']);
    }

    /**
     * The request type and its opportunity; only the opportunity's RM (or an admin) fills these forms.
     *
     * @return array{0: string, 1: Opportunity}
     */
    private function target(Request $request, string $type, int $opportunityId): array
    {
        abort_unless(array_key_exists($type, SalesRequest::TYPES), 404);
        $opportunity = Opportunity::with(Opportunity::listRelations())->findOrFail($opportunityId);
        $user = $request->user();
        abort_unless($user->isAdmin() || $opportunity->ownerRmId() === $user->id, 403, 'Only the client\'s RM sends this form.');

        if ($type === 'job_order' && ! $opportunity->isOpen()) {
            throw ValidationException::withMessages(['type' => 'This opportunity is already closed.']);
        }
        if ($type === 'closing' && ! $opportunity->isOpen()) {
            throw ValidationException::withMessages(['type' => 'This opportunity is already closed.']);
        }

        return [$type, $opportunity];
    }

    /**
     * The form's fields per type (Prompt v2 section 7). A Lot 1 job order carries no value: the auction sets it.
     *
     * @param  array<string, mixed>  $previous  a returned request's data, for its attachment
     * @return array<string, mixed>
     */
    private function validated(Request $request, string $type, Opportunity $opportunity, array $previous = []): array
    {
        $rules = match ($type) {
            'job_order' => [
                'lot' => [$opportunity->lot ? 'nullable' : 'required', Rule::in([1, 2])],
                'items' => ['required', 'string', 'min:5', 'max:2000'],
                'hazardous' => ['nullable', 'boolean'],
                'quantity' => ['nullable', 'numeric', 'min:0'],
                'unit' => ['nullable', 'string', 'max:20'],
                'frequency' => ['nullable', 'string', 'max:100'],
                'location' => ['required', 'string', 'max:255'],
                'site_contact' => ['required', 'string', 'max:255'],
                'value' => ['nullable', 'numeric', 'min:0'],
                'pricing_basis' => ['nullable', 'string', 'max:255'],
                'payment_terms' => ['nullable', 'string', 'max:255'],
                'reference' => ['required', 'string', 'max:150'],
                'reference_date' => ['required', 'date', 'before_or_equal:today'],
                'start_date' => ['nullable', 'date'],
                'special_requirements' => ['nullable', 'string', 'max:2000'],
                'planned_collections' => ['nullable', 'integer', 'min:1', 'max:1000'],
                'rm_comments' => ['required', 'string', 'min:10', 'max:2000'],
            ],
            'closing' => [
                'closing_type' => ['required', Rule::in(array_keys(SalesPipeline::CLOSING_TYPES))],
                'reason' => ['required', 'string', 'min:10', 'max:2000'],
                'competitor' => ['nullable', 'string', 'max:255'],
                'revisit_date' => ['nullable', 'required_if:closing_type,dormant,not_interested', 'date', 'after:today'],
                'rm_comments' => ['required', 'string', 'min:10', 'max:2000'],
            ],
            'delete' => [
                'reason' => ['required', 'string', 'min:10', 'max:1000'],
                'rm_comments' => ['nullable', 'string', 'max:2000'],
            ],
        };
        $rules['attachments'] = ['nullable', 'array', 'max:10'];
        $rules['attachments.*'] = ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,xls,xlsx,csv,doc,docx'];

        $data = $request->validate($rules);
        unset($data['attachments']);

        if ($type === 'job_order') {
            $data['lot'] = (int) ($opportunity->lot ?: $data['lot']);
            $data['hazardous'] = (bool) ($data['hazardous'] ?? false);
            if ($data['lot'] === 1) {
                $data['value'] = 0; // Lot 1: no value at sales, the auction sets it (the boss, 2026-11-30)
            } elseif (($data['value'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['value' => 'Enter the order value (above zero) for a Lot 2 job order.']);
            }
        }
        if ($type === 'closing') {
            $data['reason_label'] = SalesPipeline::CLOSING_TYPES[$data['closing_type']]['label'];
        }

        // Attachments (the LSO, award letter, contract, item lists…): new files join the ones already sent
        $data['attachments'] = collect($previous['attachments'] ?? [])
            ->concat(collect($request->file('attachments', []))->map(fn ($file) => ['path' => $file->store('request-attachments', 'local'), 'name' => $file->getClientOriginalName()]))
            ->values()->all();

        return $data;
    }
}
