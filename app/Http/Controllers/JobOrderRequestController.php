<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\GovernmentEntity;
use App\Models\JobOrderAsk;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\OpportunityService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Job orders from the sales side. Since 2026-12-07 (the boss) the Sales Admin fills every job order and uploads its LSO:
 * an RM asks them for one here (client, lot, a note and their documents), and the Sales Admin fills it in from their
 * list of asks, or declines it with the reason. Everyone sees the job orders they may see, with where each stands.
 */
class JobOrderRequestController extends Controller
{
    public function __construct(private readonly ApprovalService $approvals, private readonly OpportunityService $opportunities) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $requests = $this->approvals->visibleTo($user)->where('type', 'job_order')
            ->with(['submitter', 'rm', 'stateCorporation', 'governmentEntity', 'jobOrder.executionManager'])->latest()->get();
        $fills = $user->isSalesAdmin() || $user->isAdmin();

        return view('job-orders.index', [
            'requests' => $requests,
            'fills' => $fills,
            // The Sales Admin fills a job order for any client; an RM asks for one for their own clients
            'clients' => $fills ? $this->clients(null) : ($user->isRm() || $user->isSupervisor() ? $this->clients($user) : collect()),
            'asks' => $fills ? JobOrderAsk::open()->with(['rm', 'stateCorporation', 'governmentEntity'])->oldest()->get()
                : JobOrderAsk::where('rm_id', $user->id)->with(['stateCorporation', 'governmentEntity', 'salesRequest.jobOrder', 'handler'])->latest()->limit(50)->get(),
        ]);
    }

    /**
     * The Sales Admin opens the Job Order Form for a client and lot, for an RM's ask or on their own.
     */
    public function start(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSalesAdmin() || $user->isAdmin(), 403, 'The Sales Admin fills in job orders.');
        $data = $request->validate([
            'client' => ['required', 'regex:/^(sc|ge)-\d+$/'], 'lot' => ['required', Rule::in([1, 2])], 'ask' => ['nullable', 'integer'],
        ]);
        $client = $this->client($data['client']);
        $opportunity = $this->opportunities->forClientLot($client, (int) $data['lot'], $user);

        return redirect()->route('approvals.create', array_filter(['type' => 'job_order', 'opportunity' => $opportunity->id, 'ask' => $data['ask'] ?? null]));
    }

    /**
     * An RM asks the Sales Admin for a job order for one of their clients.
     */
    public function ask(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isRm() || $user->isSupervisor(), 403);
        $data = $request->validate([
            'client' => ['required', 'regex:/^(sc|ge)-\d+$/'],
            'lot' => ['required', Rule::in([1, 2])],
            'note' => ['required', 'string', 'min:10', 'max:2000'],
            'attachments' => ['nullable', 'array', 'max:10'],
            'attachments.*' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,xls,xlsx,csv,doc,docx'],
        ], [], ['note' => 'what the Sales Admin needs to know']);
        $client = $this->client($data['client']);
        $owner = $client instanceof StateCorporation ? $client->effectiveAssignedRmId() : $client->assigned_rm_id;
        abort_unless($owner === $user->id, 403, 'Only the client\'s RM asks for its job order.');

        $column = $client instanceof StateCorporation ? 'state_corporation_id' : 'government_entity_id';
        if (JobOrderAsk::open()->where($column, $client->id)->where('lot', (int) $data['lot'])->exists()) {
            throw ValidationException::withMessages(['client' => 'You have already asked for a job order for '.$client->name.' (this lot). The Sales Admin has it.']);
        }

        $ask = JobOrderAsk::create([
            $column => $client->id,
            'opportunity_id' => $client->opportunities()->where('lot', (int) $data['lot'])->value('id'),
            'lot' => (int) $data['lot'],
            'rm_id' => $user->id,
            'note' => $data['note'],
            'attachments' => collect($request->file('attachments', []))->map(fn ($file) => ['path' => $file->store('job-order-asks', 'local'), 'name' => $file->getClientOriginalName()])->values()->all(),
        ]);
        AuditLog::record('job_order_ask.created', $ask, ['client' => $client->name, 'lot' => $ask->lot]);

        return back()->with('status', 'Sent to the Sales Admin. You will see here when the job order is filled in.');
    }

    /**
     * The Sales Admin declines an ask, with the reason the RM sees.
     */
    public function decline(Request $request, JobOrderAsk $ask): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSalesAdmin() || $user->isAdmin(), 403);
        abort_unless($ask->isOpen(), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);

        $ask->update(['status' => 'declined', 'decline_reason' => $data['reason'], 'handled_by' => $user->id, 'handled_at' => now()]);
        AuditLog::record('job_order_ask.declined', $ask, ['client' => $ask->client()?->name, 'reason' => $data['reason']]);

        return back()->with('status', 'Declined. '.$ask->rm?->name.' sees the reason.');
    }

    /**
     * A file the RM attached to their ask: for the RM, sales (Sales Admin, Head of Sales) and execution (Head of
     * Execution, Execution Admin) (2026-12-09, the boss).
     */
    public function attachment(Request $request, JobOrderAsk $ask, int $index): StreamedResponse
    {
        $user = $request->user();
        abort_unless($ask->rm_id === $user->id || $user->isSalesAdmin() || $user->isAdmin() || $user->isHeadOfSales() || $user->isHeadOfOperations() || $user->isExecutionAdmin() || $user->isFinanceOfficer(), 403);
        $file = ($ask->attachments ?? [])[$index] ?? null;
        abort_unless($file && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->response($file['path'], $file['name']);
    }

    /**
     * Clients as "sc-1" / "ge-2" options: every client, or the ones assigned to this RM.
     *
     * @return Collection<int, array{id: string, name: string}>
     */
    private function clients(?User $rm): Collection
    {
        return ($rm ? $rm->effectiveStateCorporations() : StateCorporation::query())->orderBy('name')->get(['id', 'name'])
            ->map(fn ($c) => ['id' => 'sc-'.$c->id, 'name' => $c->name])
            ->concat(GovernmentEntity::query()->when($rm, fn ($q) => $q->where('assigned_rm_id', $rm->id))->orderBy('name')->get(['id', 'name'])
                ->map(fn ($e) => ['id' => 'ge-'.$e->id, 'name' => $e->name]))
            ->sortBy('name')->values();
    }

    private function client(string $key): StateCorporation|GovernmentEntity
    {
        [$kind, $id] = explode('-', $key);

        return $kind === 'sc' ? StateCorporation::findOrFail($id) : GovernmentEntity::findOrFail($id);
    }
}
