<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\JobOrder;
use App\Models\NextAction;
use App\Models\Opportunity;
use App\Models\ReportComment;
use App\Models\SalesRequest;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\OpportunityService;
use App\Support\SalesPipeline;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The sales pipeline (2026-11-30, Prompt v2 phase C): the board and list of opportunities (an RM's own, a
 * supervisor's team, every one for the Head of Sales), an opportunity's page with its stage change, Go/No-Go and
 * next actions, the RM's My Day, and the supervisor's review queue. The rules live in OpportunityService.
 */
class PipelineController extends Controller
{
    public function __construct(private readonly OpportunityService $service) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $filters = [
            'lot' => in_array($request->query('lot'), ['0', '1', '2'], true) ? (int) $request->query('lot') : null,
            'stage' => array_key_exists((string) $request->query('stage'), SalesPipeline::STAGES) ? (string) $request->query('stage') : null,
            'rm_id' => ctype_digit((string) $request->query('rm_id')) ? (int) $request->query('rm_id') : null,
            'supervisor_id' => ctype_digit((string) $request->query('supervisor_id')) ? (int) $request->query('supervisor_id') : null,
            'q' => trim((string) $request->query('q')) ?: null,
            'view' => $request->query('view') === 'list' ? 'list' : 'board',
            'flag' => in_array($request->query('flag'), ['stale', 'review', 'unclassified', 'orphan', 'go_no_go', 'qualified'], true) ? $request->query('flag') : null,
        ];

        $opportunities = $this->service->visibleTo($user)->open()
            ->with([...Opportunity::listRelations(), 'nextActions' => fn ($q) => $q->where('status', 'open')])
            ->when($filters['lot'] !== null, fn ($q) => $q->where('lot', $filters['lot']))
            ->when($filters['stage'], fn ($q, $v) => $q->where('stage', $v))
            ->when($filters['rm_id'], fn ($q, $v) => $q->ownedBy([$v]))
            ->when($filters['supervisor_id'], fn ($q, $v) => $q->ownedBy([$v, ...User::where('supervisor_id', $v)->pluck('id')->all()]))
            ->when($filters['q'], fn ($q, $v) => $q->where(fn ($w) => $w->whereHas('stateCorporation', fn ($c) => $c->where('name', 'like', "%{$v}%"))->orWhereHas('governmentEntity', fn ($e) => $e->where('name', 'like', "%{$v}%"))))
            ->when($filters['flag'] === 'review', fn ($q) => $q->where('review_stage', true))
            ->when($filters['flag'] === 'unclassified', fn ($q) => $q->where('lot', 0))
            ->when($filters['flag'] === 'go_no_go', fn ($q) => $q->where('go_no_go', 'pending'))
            ->orderByDesc('stage_changed_at')
            ->get();

        $users = User::whereIn('role', [User::ROLE_RM, User::ROLE_SUPERVISOR])->get(['id', 'name', 'supervisor_id', 'is_active', 'role'])->keyBy('id');
        $rows = $opportunities->map(fn (Opportunity $o) => $this->row($o, $users));
        $rows = (match ($filters['flag']) {
            'stale' => $rows->where('stale', true),
            'orphan' => $rows->where('orphan', true),
            'qualified' => $rows->filter(fn ($r) => $r['opportunity']->isQualified()),
            default => $rows,
        })->values();

        return view('pipeline.index', [
            'rows' => $rows,
            'byStage' => $rows->groupBy('stage'),
            'filters' => $filters,
            'rms' => $user->isRm() ? collect() : $users->where('role', User::ROLE_RM)->sortBy('name'),
            'supervisors' => $user->isAdmin() || $user->isHeadOfSales() ? User::where('role', User::ROLE_SUPERVISOR)->orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    public function show(Request $request, Opportunity $opportunity): View
    {
        $user = $request->user();
        abort_unless($this->service->canSee($user, $opportunity), 403);
        $opportunity->load([...Opportunity::listRelations(), 'history.user', 'nextActions.owner', 'lsos', 'serviceOrders']);

        return view('pipeline.show', [
            'opportunity' => $opportunity,
            'client' => $opportunity->client(),
            'owner' => $opportunity->ownerRm(),
            'reports' => $opportunity->reports()->with(['rm', 'reviewComments.user'])->orderByDesc('report_date')->orderByDesc('id')->limit(20)->get(),
            'requests' => SalesRequest::where('opportunity_id', $opportunity->id)->latest()->get(),
            'jobOrders' => JobOrder::where('opportunity_id', $opportunity->id)->latest()->get(),
            'canManage' => $this->service->canManage($user, $opportunity),
            'canOverride' => $this->service->canOverride($user, $opportunity),
            'isOwner' => $opportunity->ownerRmId() === $user->id || $user->isAdmin(),
        ]);
    }

    public function move(Request $request, Opportunity $opportunity): RedirectResponse
    {
        abort_unless($this->service->canManage($request->user(), $opportunity), 403);
        $data = $request->validate([
            'stage' => ['required', Rule::in(array_keys(SalesPipeline::STAGES))],
            'note' => ['required', 'string', 'max:2000'],
            'criteria' => ['nullable', 'array'],
            'criteria.*' => ['string'],
            'override' => ['nullable', 'boolean'],
        ]);

        $this->service->changeStage($opportunity, $data['stage'], $request->user(), $data['note'], $data['criteria'] ?? [], (bool) ($data['override'] ?? false));

        return back()->with('status', 'Moved to '.SalesPipeline::STAGES[$data['stage']].'.');
    }

    public function goNoGo(Request $request, Opportunity $opportunity): RedirectResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['go', 'no_go'])], 'note' => ['required', 'string', 'min:5', 'max:1000']]);
        $this->service->decideGoNoGo($opportunity, $data['decision'], $request->user(), $data['note']);

        return back()->with('status', $data['decision'] === 'go' ? 'Go recorded.' : 'No-Go recorded; the opportunity is closed as lost.');
    }

    public function storeNextAction(Request $request, Opportunity $opportunity): RedirectResponse
    {
        abort_unless($this->service->canManage($request->user(), $opportunity), 403);
        $data = $request->validate([
            'next_action_type' => ['required', Rule::in(array_keys(SalesPipeline::ACTION_TYPES))],
            'next_action_due' => ['required', 'date'],
            'next_action_note' => ['nullable', 'string', 'max:255'],
        ]);

        $owner = $opportunity->ownerRm() ?? $request->user();
        $this->service->addNextAction($opportunity, $data['next_action_type'], $data['next_action_due'], $data['next_action_note'] ?? null, $owner, replaceOpen: false);
        $opportunity->update(['last_activity_at' => now()]);

        return back()->with('status', 'Next action added.');
    }

    public function completeNextAction(Request $request, NextAction $nextAction): RedirectResponse
    {
        abort_unless($this->service->canManage($request->user(), $nextAction->opportunity), 403);
        $nextAction->update(['status' => 'done', 'done_at' => now()]);
        $nextAction->opportunity->update(['last_activity_at' => now()]);
        AuditLog::record('next_action.done', $nextAction->opportunity, ['action' => $nextAction->type, 'due' => $nextAction->due_date->toDateString()]);

        return back()->with('status', 'Marked done.');
    }

    /**
     * The RM's day: overdue and due next actions, stale opportunities, clients with no report lately, lots to
     * classify, stages to review, and supervisor comments to acknowledge.
     */
    public function myDay(Request $request): View
    {
        $user = $request->user();
        $opportunities = $this->service->visibleTo($user)->open()->with(Opportunity::listRelations())->get();
        $actions = NextAction::with('opportunity.stateCorporation', 'opportunity.governmentEntity')
            ->where('status', 'open')->where('owner_id', $user->id)->orderBy('due_date')->get();

        return view('pipeline.my-day', [
            'overdue' => $actions->filter(fn ($a) => $a->due_date->lt(today())),
            'today' => $actions->filter(fn ($a) => $a->due_date->isToday()),
            'upcoming' => $actions->filter(fn ($a) => $a->due_date->gt(today()) && $a->due_date->lte(today()->addDays(7))),
            'stale' => $opportunities->filter->isStale()->sortBy(fn ($o) => $o->last_activity_at?->timestamp ?? 0)->take(30),
            'unclassified' => $opportunities->where('lot', 0)->take(50),
            'review' => $opportunities->where('review_stage', true)->take(50),
            'withoutNextAction' => $opportunities->filter(fn ($o) => $o->stage !== SalesPipeline::CLOSING && ! $o->nextActions()->where('status', 'open')->exists())->take(30),
            'comments' => ReportComment::with('report.client', 'user')->whereNull('acknowledged_at')
                ->whereHas('report', fn ($q) => $q->where('rm_id', $user->id))->latest()->get(),
            'requests' => SalesRequest::where('submitted_by', $user->id)->whereIn('status', ['returned'])->latest()->get(),
            'opportunityCount' => $opportunities->count(),
        ]);
    }

    /**
     * The supervisor's queue: reports to review, Go/No-Go decisions, RMs asking for help, requests to approve,
     * RMs with no activity, and (for the Head of Sales and admins) clients needing another RM and bad follow-up dates.
     */
    public function review(Request $request): View
    {
        $user = $request->user();
        abort_unless($user->isSupervisor() || $user->isHeadOfSales() || $user->isAdmin(), 403);

        $rmIds = $user->isSupervisor() ? [$user->id, ...$user->rms()->pluck('id')->all()] : User::whereIn('role', [User::ROLE_RM, User::ROLE_SUPERVISOR])->pluck('id')->all();
        $reports = ClientReport::with(['client', 'rm', 'opportunity', 'reviewComments.user'])->whereIn('rm_id', $rmIds)
            ->whereNull('reviewed_at')->where('created_at', '>=', now()->subDays(30))->orderByDesc('created_at')->limit(60)->get();
        $opportunities = $this->service->visibleTo($user)->open()->with(Opportunity::listRelations())->get();
        $users = User::whereIn('id', $rmIds)->get()->keyBy('id');
        $broad = $user->isHeadOfSales() || $user->isAdmin();

        return view('pipeline.review', [
            'broad' => $broad,
            'reports' => $reports,
            'goNoGo' => $opportunities->where('go_no_go', 'pending')->where('stage', SalesPipeline::PROPOSAL),
            'needsHelp' => $reports->where('needs_help', true),
            'flagged' => $reports->filter(fn ($r) => ! empty($r->intel['flag_duplicate'])),
            'pendingRequests' => SalesRequest::pending()->with('submitter')->get()->filter(fn ($r) => app(ApprovalService::class)->canAct($user, $r)),
            'quietRms' => $users->filter(fn (User $u) => $u->is_active && $u->isRm())
                ->reject(fn (User $u) => ClientReport::where('rm_id', $u->id)->where('report_date', '>=', today()->subDays(7))->exists()),
            'orphans' => $broad ? $opportunities->filter->needsReassignment()->take(100) : collect(),
            'badDates' => $broad ? ClientReport::with('client', 'rm')->whereNotNull('follow_up_date')
                ->where(fn ($q) => $q->whereColumn('follow_up_date', '<', 'report_date')->orWhereRaw('follow_up_date > report_date + '.$this->interval('1 year')))
                ->orderByDesc('report_date')->limit(100)->get() : collect(),
        ]);
    }

    public function reviewReport(Request $request, ClientReport $report): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->isSupervisor() || $user->isHeadOfSales() || $user->isAdmin(), 403);
        $data = $request->validate(['comment' => ['nullable', 'string', 'max:2000']]);

        if (! empty($data['comment'])) {
            $report->reviewComments()->create(['user_id' => $user->id, 'body' => $data['comment']]);
        }
        $report->update(['reviewed_at' => now(), 'reviewed_by' => $user->id]);
        AuditLog::record('client.report_reviewed', $report, ['comment' => $data['comment'] ?? null]);

        return back()->with('status', 'Report reviewed.');
    }

    public function acknowledge(Request $request, ReportComment $comment): RedirectResponse
    {
        abort_unless($comment->report?->rm_id === $request->user()->id || $request->user()->isAdmin(), 403);
        $comment->update(['acknowledged_at' => now()]);

        return back()->with('status', 'Comment acknowledged.');
    }

    /**
     * A board or list row: the opportunity with its owner, supervisor and flags.
     *
     * @param  Collection<int, User>  $users
     * @return array<string, mixed>
     */
    private function row(Opportunity $opportunity, Collection $users): array
    {
        $owner = $users->get($opportunity->ownerRmId() ?? 0);
        $supervisor = $owner?->isSupervisor() ? $owner : $users->get($owner?->supervisor_id ?? 0);
        $next = $opportunity->nextActions->sortBy('due_date')->first();

        return [
            'opportunity' => $opportunity,
            'client' => $opportunity->client(),
            'stage' => $opportunity->stage,
            'owner' => $owner,
            'supervisor' => $supervisor,
            'next' => $next,
            'overdue' => $next?->due_date->lt(today()) ?? false,
            'stale' => $opportunity->isStale(),
            'orphan' => $owner === null || ! $owner->is_active || ($owner->isRm() && ! $owner->supervisor_id),
            'days' => $opportunity->daysInStage(),
        ];
    }

    /**
     * An interval literal for the current database (Postgres in tests, MySQL in production).
     */
    private function interval(string $interval): string
    {
        return DB::getDriverName() === 'pgsql' ? "interval '{$interval}'" : 'INTERVAL '.strtoupper($interval);
    }
}
