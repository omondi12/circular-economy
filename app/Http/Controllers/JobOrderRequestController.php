<?php

namespace App\Http\Controllers;

use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Services\ApprovalService;
use App\Services\OpportunityService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Job orders from the sales side (2026-11-30, the boss): the RM's way into the Job Order Form for any of their
 * clients, and the list of job orders they (or their team) sent, with where each stands: with the supervisor, the
 * Head of Sales, waiting for the Head of Operations, or in execution.
 */
class JobOrderRequestController extends Controller
{
    public function __construct(private readonly ApprovalService $approvals, private readonly OpportunityService $opportunities) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $requests = $this->approvals->visibleTo($user)->where('type', 'job_order')
            ->with(['submitter', 'stateCorporation', 'governmentEntity', 'jobOrder.executionManager'])->latest()->get();

        $clients = collect();
        if ($user->isRm() || $user->isSupervisor() || $user->isAdmin()) {
            $clients = ($user->isAdmin() ? StateCorporation::query() : $user->effectiveStateCorporations())->orderBy('name')->get(['id', 'name'])
                ->map(fn ($c) => ['id' => 'sc-'.$c->id, 'name' => $c->name])
                ->concat(GovernmentEntity::query()->when(! $user->isAdmin(), fn ($q) => $q->where('assigned_rm_id', $user->id))->orderBy('name')->get(['id', 'name'])
                    ->map(fn ($e) => ['id' => 'ge-'.$e->id, 'name' => $e->name]))
                ->sortBy('name')->values();
        }

        return view('job-orders.index', ['requests' => $requests, 'clients' => $clients]);
    }

    /**
     * Pick the client and lot, then open the form on that client's opportunity for the lot.
     */
    public function start(Request $request): RedirectResponse
    {
        $data = $request->validate(['client' => ['required', 'regex:/^(sc|ge)-\d+$/'], 'lot' => ['required', Rule::in([1, 2])]]);
        [$kind, $id] = explode('-', $data['client']);
        $client = $kind === 'sc' ? StateCorporation::findOrFail($id) : GovernmentEntity::findOrFail($id);
        $user = $request->user();
        $owner = $client instanceof StateCorporation ? $client->effectiveAssignedRmId() : $client->assigned_rm_id;
        abort_unless($user->isAdmin() || $owner === $user->id, 403, 'Only the client\'s RM sends its job order.');

        $opportunity = $this->opportunities->forClientLot($client, (int) $data['lot'], $user);

        return redirect()->route('approvals.create', ['type' => 'job_order', 'opportunity' => $opportunity->id]);
    }
}
