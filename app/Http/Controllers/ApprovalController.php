<?php

namespace App\Http\Controllers;

use App\Models\ApprovalDelegate;
use App\Models\AuditLog;
use App\Models\JobOrderAsk;
use App\Models\Lso;
use App\Models\Opportunity;
use App\Models\SalesRequest;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\ExecutionService;
use App\Services\OpportunityService;
use App\Support\SalesPipeline;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        return view('approvals.create', ['type' => $type, 'opportunity' => $opportunity, 'client' => $opportunity->client(), 'data' => [],
            'ask' => $this->ask($request, $opportunity, (int) $request->query('ask'))]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$type, $opportunity] = $this->target($request, (string) $request->input('type'), (int) $request->input('opportunity_id'));
        $ask = $type === 'job_order' ? $this->ask($request, $opportunity, (int) $request->input('ask_id')) : null;
        $data = $this->validated($request, $type, $opportunity);

        $salesRequest = DB::transaction(function () use ($type, $opportunity, $data, $request, $ask) {
            $salesRequest = $this->approvals->submit($type, $opportunity->client(), $opportunity, $data, $request->user());
            if ($ask) {
                $ask->update(['status' => 'filled', 'sales_request_id' => $salesRequest->id, 'handled_by' => $request->user()->id, 'handled_at' => now()]);
                AuditLog::record('job_order_ask.filled', $ask, ['client' => $opportunity->client()?->name, 'rm' => $ask->rm?->name]);
            }

            return $salesRequest;
        });

        return redirect()->route('approvals.show', $salesRequest)->with('status', SalesRequest::TYPES[$type].' sent for approval.');
    }

    /**
     * The RM's open request the Sales Admin is filling this job order for, if any.
     */
    private function ask(Request $request, Opportunity $opportunity, int $askId): ?JobOrderAsk
    {
        if ($askId === 0) {
            return null;
        }
        $ask = JobOrderAsk::with('rm')->whereKey($askId)->open()->first();
        $client = $opportunity->client();
        abort_unless($ask && $client && ($client instanceof StateCorporation ? $ask->state_corporation_id : $ask->government_entity_id) === $client->id, 404);

        return $ask;
    }

    public function show(Request $request, SalesRequest $salesRequest): View
    {
        $user = $request->user();
        abort_unless($this->approvals->canView($user, $salesRequest), 403);
        $salesRequest->load(['steps.user', 'submitter.supervisor', 'opportunity', 'jobOrder']);

        return view('approvals.show', [
            'r' => $salesRequest,
            'ask' => JobOrderAsk::where('sales_request_id', $salesRequest->id)->latest('id')->first(),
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
        abort_unless($this->approvals->canView($request->user(), $salesRequest) || $request->user()->isExecutionManager(), 403);
        $file = ($salesRequest->data['attachments'] ?? [])[$index] ?? (isset($salesRequest->data['attachment_path']) && $index === 0 ? ['path' => $salesRequest->data['attachment_path'], 'name' => $salesRequest->data['attachment_name'] ?? 'attachment'] : null);
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->response($file['path'], $file['name']);
    }

    /**
     * The LSO the Sales Admin uploaded with a Lot 1 job order (2026-12-09, the boss): for the Head of Sales deciding
     * it, the Sales Admin, the Head of Execution, the Execution Admin and the Execution Managers.
     */
    public function lsoDocument(Request $request, SalesRequest $salesRequest): StreamedResponse
    {
        abort_unless($this->approvals->canView($request->user(), $salesRequest) || $request->user()->isExecutionManager(), 403);
        $file = $salesRequest->data['lso_document'] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->response($file['path'], $file['name']);
    }

    /**
     * The request type and its opportunity. The Sales Admin (or an admin) fills job orders (2026-12-07, the boss); the
     * opportunity's RM (or an admin) fills the others.
     *
     * @return array{0: string, 1: Opportunity}
     */
    private function target(Request $request, string $type, int $opportunityId): array
    {
        abort_unless(array_key_exists($type, SalesRequest::TYPES), 404);
        $opportunity = Opportunity::with(Opportunity::listRelations())->findOrFail($opportunityId);
        $user = $request->user();
        if ($type === 'job_order') {
            abort_unless($user->isAdmin() || $user->isSalesAdmin(), 403, 'The Sales Admin fills in job orders. Ask them for one from Job Orders.');
        } else {
            abort_unless($user->isAdmin() || $opportunity->ownerRmId() === $user->id, 403, 'Only the client\'s RM sends this form.');
        }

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
                // Lot 1: the LSO, uploaded by the Sales Admin (2026-12-07); WIC records it when the Head of Sales approves
                'lso_amount' => ['nullable', 'numeric', 'min:1'],
                'lso_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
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
                $data = $this->lso($request, $opportunity, $data, $previous);
            } elseif (($data['value'] ?? 0) <= 0) {
                throw ValidationException::withMessages(['value' => 'Enter the order value (above zero) for a Lot 2 job order.']);
            }
        }
        if ($type === 'closing') {
            $data['reason_label'] = SalesPipeline::CLOSING_TYPES[$data['closing_type']]['label'];
        }

        unset($data['lso_document']);
        if (isset($previous['lso_document']) && ! isset($data['lso_document_file'])) {
            $data['lso_document'] = $previous['lso_document'];
        }
        if (isset($data['lso_document_file'])) {
            $data['lso_document'] = $data['lso_document_file'];
            unset($data['lso_document_file']);
        }

        // Attachments (the LSO, award letter, contract, item lists…): new files join the ones already sent
        $data['attachments'] = collect($previous['attachments'] ?? [])
            ->concat(collect($request->file('attachments', []))->map(fn ($file) => ['path' => $file->store('request-attachments', 'local'), 'name' => $file->getClientOriginalName()]))
            ->values()->all();

        return $data;
    }

    /**
     * A Lot 1 job order's LSO: an LSO already in WIC under that reference must be this client's; a new one needs its
     * value and document (kept from a returned request when not uploaded again).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    private function lso(Request $request, Opportunity $opportunity, array $data, array $previous): array
    {
        $existing = Lso::where('reference_number', trim((string) $data['reference']))->first();
        if ($existing) {
            $columns = app(ExecutionService::class)->clientColumns($opportunity->client());
            if ($existing->state_corporation_id !== $columns['state_corporation_id'] || ($columns['state_corporation_id'] === null && ($existing->ministry_id !== $columns['ministry_id'] || $existing->state_department_id !== $columns['state_department_id'] || $existing->institution_id !== $columns['institution_id']))) {
                throw ValidationException::withMessages(['reference' => 'LSO '.$existing->reference_number.' is already recorded for another client. Check the reference.']);
            }
            unset($data['lso_amount']);

            return $data;
        }

        if (! isset($data['lso_amount'])) {
            throw ValidationException::withMessages(['lso_amount' => 'Enter the amount the materials are worth, as stated on the LSO.']);
        }
        if ($request->hasFile('lso_document')) {
            $file = $request->file('lso_document');
            $data['lso_document_file'] = ['path' => $file->store('lso-documents', 'local'), 'name' => $file->getClientOriginalName(), 'mime' => $file->getClientMimeType()];
        } elseif (! isset($previous['lso_document'])) {
            throw ValidationException::withMessages(['lso_document' => 'Upload the LSO (photo or scan).']);
        }

        return $data;
    }
}
