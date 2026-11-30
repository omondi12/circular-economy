<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\OpportunityService;
use App\Services\ReportActivity;
use App\Services\ReportAnalysis;
use App\Services\ReportRecorder;
use App\Support\ClientReportOptions;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Daily engagement reports - the admin-side data-entry surface for
 * whoever the boss assigns to transcribe the RMs' WhatsApp updates
 * (2026-09-02/03 brief). Scoped to one client at a time (reached via the
 * "Report" action on the Clients tab of Assign RMs), rather than a
 * separate free-standing page - the institution and its usual RM are
 * already known from context, so the form only asks what isn't already
 * known.
 */
class ClientReportController extends Controller
{
    /**
     * Every report across every client, newest first - the boss's own
     * view for reading through what's been logged, distinct from the
     * per-client index() below which is the data-entry surface. Public
     * (2026-09-03, per the boss - he doesn't want to log in just to
     * read reports); only logging a new report stays behind admin login.
     */
    public function all(Request $request): View
    {
        $filters = [
            'q' => $request->string('q')->toString() ?: null,
            'rm_id' => $request->string('rm_id')->toString() ?: null,
            'current_stage' => $request->string('current_stage')->toString() ?: null,
            'stage' => array_key_exists($request->string('stage')->toString(), ClientReportOptions::mainStages()) ? $request->string('stage')->toString() : null,
        ];

        $reports = ClientReport::query()
            ->with(['client', 'governmentEntity', 'rm', 'createdBy'])
            ->when($filters['q'], fn ($q, $v) => $q->where(fn ($w) => $w->whereHas('client', fn ($cq) => $cq->where('name', 'like', "%{$v}%"))->orWhereHas('governmentEntity', fn ($eq) => $eq->where('name', 'like', "%{$v}%"))))
            ->when($filters['rm_id'], fn ($q, $v) => $q->where('rm_id', $v))
            ->when($filters['stage'], fn ($q, $v) => $q->where('stage', $v))
            ->when($filters['current_stage'], fn ($q, $v) => $q->where('current_stage', $v))
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('reports.index', [
            'reports' => $reports,
            'filters' => $filters,
            'rms' => User::assignableRms()->orderBy('name')->get(),
            'stages' => ClientReportOptions::STAGES,
            'mainStages' => ClientReportOptions::mainStages(),
            'totalReports' => ClientReport::count(),
            'lastByRm' => app(ReportActivity::class)->lastByRm(),
        ]);
    }

    /**
     * The analysis of the RMs' reports: clients from the most critical to the least, the most-reported clients, the
     * pipeline, and which RMs report well, are new or are not active (ReportAnalysis). On the boss's dashboard link.
     */
    public function analysis(): View
    {
        return view('reports.analysis', app(ReportAnalysis::class)->build());
    }

    /**
     * Any admin-area user can view/log a report for any client (2026-09-08
     * - the boss wants supervisors able to see every report, not just
     * their own team's, since they're the ones transcribing what RMs
     * report to them). Only editing an existing report stays restricted
     * (see editReport/updateReport).
     */
    public function index(StateCorporation $client): View
    {
        $reports = $client->reports()
            ->with(['rm', 'createdBy'])
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->paginate(20);

        return view('admin.clients.reports', [
            'client' => $client,
            'reports' => $reports,
            'rms' => $this->assignableRms(),
            'engagementTypes' => ClientReportOptions::ENGAGEMENT_TYPES,
            'stages' => ClientReportOptions::STAGES,
        ]);
    }

    public function store(Request $request, StateCorporation $client, ReportRecorder $recorder): RedirectResponse
    {
        $data = $request->validate(ReportRecorder::rules());
        $recorder->record($client, $data, $request->user(), (int) ($data['rm_id'] ?? $client->effectiveAssignedRmId() ?? $request->user()->id), $request->file('document'));

        return redirect()->route('admin.clients.reports.index', $client)
            ->with('status', "Report logged for {$client->name}.");
    }

    /**
     * Editing a logged report: admins can edit any report; a supervisor
     * can only edit one they personally logged themselves (2026-09-08) -
     * they can now view and log a report against any client, but
     * correcting an entry stays limited to whoever actually typed it in,
     * not just anyone on the same or a different team.
     */
    public function editReport(ClientReport $report): View
    {
        $this->authorizeReportEdit($report);

        return view('admin.reports.edit', [
            'report' => $report->load('client'),
            'rms' => User::assignableRms()->orderBy('name')->get(),
            'engagementTypes' => ClientReportOptions::ENGAGEMENT_TYPES,
            'stages' => ClientReportOptions::STAGES,
        ]);
    }

    public function updateReport(Request $request, ClientReport $report): RedirectResponse
    {
        $this->authorizeReportEdit($report);

        $data = $this->validatedReport($request, $report);

        $report->update($data);

        AuditLog::record('client.report_updated', $report, [
            'client' => $report->clientName(),
            'report_date' => $data['report_date'],
            'current_stage' => $data['current_stage'],
        ]);

        return redirect()->route('reports.index')->with('status', 'Report updated.');
    }

    /**
     * An RM's own client list, for picking who to log a report against
     * (2026-09-22, per the boss - RMs weren't self-reporting at all, only
     * an admin transcribing from WhatsApp). Scoped to clients actually
     * assigned to this RM; admins land here too (to help/test) and see
     * every client instead.
     */
    public function rmClients(Request $request): View
    {
        $user = Auth::user();
        $search = $request->string('q')->toString() ?: null;

        $clients = ($user->isAdmin() ? StateCorporation::query() : $user->effectiveStateCorporations())
            ->withCount('reports')
            ->with('ministry.parent')
            ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
            ->orderBy('name')
            ->get();

        // Ministries, state departments and institutions assigned to them can be reported on too (2026-11-30)
        $entities = GovernmentEntity::query()->withCount('reports')
            ->when(! $user->isAdmin(), fn ($q) => $q->where('assigned_rm_id', $user->id), fn ($q) => $q->whereNotNull('assigned_rm_id'))
            ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
            ->orderBy('level')->orderBy('name')->limit(500)->get();

        return view('rm.clients', [
            'entities' => $entities,
            'clients' => $clients,
            'search' => $search,
            'routePrefix' => $this->routePrefix(),
        ]);
    }

    /**
     * The RM's own version of the admin report form - same fields minus
     * the RM picker (it's always them), scoped to a client actually
     * assigned to them.
     */
    public function rmShow(StateCorporation $client): View
    {
        $this->authorizeOwnClient($client);

        $reports = $client->reports()
            ->with(['rm', 'createdBy'])
            ->orderByDesc('report_date')
            ->orderByDesc('id')
            ->paginate(20);

        return view('rm.client-reports', [
            'client' => $client,
            'reports' => $reports,
            'engagementTypes' => ClientReportOptions::ENGAGEMENT_TYPES,
            'stages' => ClientReportOptions::STAGES,
            'routePrefix' => $this->routePrefix(),
        ]);
    }

    /**
     * The report page for a ministry, state department or institution assigned to the RM (2026-11-30): the same form
     * and history as a state corporation's.
     */
    public function rmEntityShow(GovernmentEntity $entity): View
    {
        $this->authorizeOwnEntity($entity);

        return view('rm.client-reports', [
            'client' => $entity,
            'reports' => $entity->reports()->with(['rm', 'createdBy'])->orderByDesc('report_date')->orderByDesc('id')->paginate(20),
            'engagementTypes' => ClientReportOptions::ENGAGEMENT_TYPES,
            'stages' => ClientReportOptions::STAGES,
            'routePrefix' => $this->routePrefix(),
            'storeRoute' => route($this->routePrefix().'.entities.reports.store', $entity),
        ]);
    }

    public function rmEntityStore(Request $request, GovernmentEntity $entity, ReportRecorder $recorder): RedirectResponse
    {
        $this->authorizeOwnEntity($entity);

        $data = $request->validate(ReportRecorder::rules());
        unset($data['rm_id']);
        $recorder->record($entity, $data, $request->user(), $request->user()->id, $request->file('document'));

        return redirect()->route($this->routePrefix().'.entities.reports.index', $entity)
            ->with('status', "Report logged for {$entity->name}.");
    }

    private function authorizeOwnEntity(GovernmentEntity $entity): void
    {
        abort_unless(Auth::user()->isAdmin() || $entity->assigned_rm_id === Auth::id(), 403);
    }

    public function rmStore(Request $request, StateCorporation $client, ReportRecorder $recorder): RedirectResponse
    {
        $this->authorizeOwnClient($client);

        $data = $request->validate(ReportRecorder::rules());
        unset($data['rm_id']);
        $recorder->record($client, $data, $request->user(), $request->user()->id, $request->file('document'));

        return redirect()->route($this->routePrefix().'.clients.reports.index', $client)
            ->with('status', "Report logged for {$client->name}.");
    }

    /**
     * An RM self-correcting a report they logged themselves - distinct
     * from editReport()/updateReport() above (admin/supervisor, no time
     * limit): here the RM can only edit their own report, and only within
     * 24 hours of logging it (2026-10-09, per the boss - RMs previously
     * had no self-service correction at all). An admin can also reach
     * this one (same "land here too, to help/test" allowance as
     * rmClients()), unrestricted by the window.
     */
    public function rmEditReport(ClientReport $report): View
    {
        $this->authorizeRmReportEdit($report);

        return view('rm.report-edit', [
            'report' => $report->load('client'),
            'engagementTypes' => ClientReportOptions::ENGAGEMENT_TYPES,
            'stages' => ClientReportOptions::STAGES,
            'routePrefix' => $this->routePrefix(),
        ]);
    }

    public function rmUpdateReport(Request $request, ClientReport $report): RedirectResponse
    {
        $this->authorizeRmReportEdit($report);

        $data = $this->validatedReport($request, $report);
        // The RM edit form has no RM picker (it's always them, same as
        // rmStore()) - drop the key entirely rather than let the absent
        // field's null wipe out the rm_id set at creation.
        unset($data['rm_id']);

        $report->update($data);

        AuditLog::record('client.report_updated', $report, [
            'client' => $report->clientName(),
            'report_date' => $data['report_date'],
            'current_stage' => $data['current_stage'],
        ]);

        return redirect()->to($report->state_corporation_id
            ? route($this->routePrefix().'.clients.reports.index', $report->state_corporation_id)
            : route($this->routePrefix().'.entities.reports.index', $report->government_entity_id))
            ->with('status', 'Report updated.');
    }

    /**
     * This shared RM self-service surface (My Clients, log/edit a report)
     * is now also reachable by a supervisor for a client assigned
     * directly to them (2026-10-26, per the boss - "we had put
     * supervisor to have clients, we need to enable them to log a
     * report"). Every underlying query here was already role-agnostic
     * (effectiveStateCorporations()/authorizeOwnClient() match by user
     * id, not role), so the only thing that needed role-awareness is
     * which route group's names to build - rm.* or supervisor.*, same
     * controller actions either way. Defaults to 'rm' for an admin
     * landing here too (unchanged "land here to help/test" allowance).
     */
    private function routePrefix(): string
    {
        return Auth::user()->isSupervisor() ? 'supervisor' : 'rm';
    }

    private function authorizeRmReportEdit(ClientReport $report): void
    {
        $viewer = Auth::user();

        abort_unless($viewer->isAdmin() || $report->created_by === $viewer->id, 403);
        abort_unless($viewer->isAdmin() || $report->isWithinRmEditWindow(), 403);
    }

    private function authorizeOwnClient(StateCorporation $client): void
    {
        $user = Auth::user();

        abort_unless($user->isAdmin() || $client->effectiveAssignedRmId() === $user->id, 403);
    }

    /**
     * Correcting a logged report (2026-11-30): its own fields only. The stage belongs to the opportunity now and is
     * changed on the pipeline, not by editing a report.
     *
     * @return array<string, mixed>
     */
    private function validatedReport(Request $request, ?ClientReport $existing = null): array
    {
        $data = $request->validate([
            'rm_id' => ['nullable', 'integer', 'exists:users,id'],
            'report_date' => ['required', 'date', 'before_or_equal:today'],
            'engagement_type' => ['required', Rule::in(ClientReportOptions::ENGAGEMENT_TYPES)],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'contact_person_phone' => ['nullable', 'string', 'max:30'],
            'outcome' => ['required', 'string', 'max:2000'],
            'next_action' => ['nullable', 'string', 'max:255'],
            'follow_up_date' => ['nullable', 'date', 'after:report_date', 'before:'.today()->addDays(OpportunityService::NEXT_ACTION_WINDOW_DAYS + 1)->toDateString()],
            'comments' => ['nullable', 'string', 'max:2000'],
        ]);

        return $data + ['current_stage' => $existing?->current_stage];
    }

    /**
     * A report's document (auction list or invoice), streamed from private storage: for signed-in users and the
     * boss's dashboard link, like the reports themselves.
     */
    public function document(ClientReport $report): StreamedResponse
    {
        abort_unless($report->document_path && Storage::disk('local')->exists($report->document_path), 404);

        return Storage::disk('local')->response($report->document_path, $report->document_original_filename);
    }

    /**
     * The RM dropdown for logging a report - unrestricted (2026-09-08):
     * since a supervisor can now log a report against any client, the RM
     * they pick shouldn't be artificially limited to their own team.
     */
    private function assignableRms()
    {
        return User::assignableRms()->orderBy('name')->get();
    }

    private function authorizeReportEdit(ClientReport $report): void
    {
        $viewer = auth()->user();

        abort_unless($viewer->isAdmin() || $report->created_by === $viewer->id, 403);
    }
}
