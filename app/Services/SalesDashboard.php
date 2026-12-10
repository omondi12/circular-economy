<?php

namespace App\Services;

use App\Models\ClientReport;
use App\Models\Lso;
use App\Models\NextAction;
use App\Models\Opportunity;
use App\Models\OpportunityStageHistory;
use App\Models\RmTarget;
use App\Models\SalesRequest;
use App\Models\User;
use App\Support\SalesPipeline;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The sales dashboard (2026-11-30, Prompt v2 section 10): the pipeline by lot and stage with conversion, time in
 * stage, stale and overdue counts and the waiting-on breakdown; reporting against expected, report quality per RM,
 * accounts with no activity, orphans and unclassified lots; approvals and closings; targets against actual. Drills
 * from the Head of Sales to a supervisor, an RM and their accounts through the filters.
 */
class SalesDashboard
{
    /**
     * Reports expected from each active RM per working day.
     */
    public const REPORTS_PER_RM_PER_DAY = 1;

    public function __construct(private readonly OpportunityService $opportunities) {}

    /**
     * @param  array{from: string, to: string, lot: ?int, supervisor_id: ?int, rm_id: ?int, stage: ?string}  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters, ?User $viewer): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();

        // Who is in scope: everyone for the Head of Sales, admins and the boss's link; a supervisor's team; an RM
        $team = User::whereIn('role', [User::ROLE_RM, User::ROLE_SUPERVISOR])->get(['id', 'name', 'role', 'supervisor_id', 'is_active', 'created_at']);
        $scope = match (true) {
            $viewer?->isSupervisor() => $team->filter(fn ($u) => $u->id === $viewer->id || $u->supervisor_id === $viewer->id),
            $viewer?->isRm() => $team->where('id', $viewer->id),
            default => $team,
        };
        if ($filters['supervisor_id']) {
            $scope = $scope->filter(fn ($u) => $u->id === $filters['supervisor_id'] || $u->supervisor_id === $filters['supervisor_id']);
        }
        if ($filters['rm_id']) {
            $scope = $scope->where('id', $filters['rm_id']);
        }
        $rmIds = $scope->pluck('id')->all();
        $everyone = ! $filters['supervisor_id'] && ! $filters['rm_id'] && ($viewer === null || $viewer->seesAllSales() || $viewer->isOfficeAdmin());

        $all = ($everyone ? Opportunity::query() : Opportunity::query()->ownedBy($rmIds ?: [0]))
            ->with(Opportunity::listRelations())
            ->when($filters['lot'] !== null, fn ($q) => $q->where('lot', $filters['lot']))
            ->get();
        $open = $all->whereNull('outcome')->when($filters['stage'], fn ($c, $s) => $c->where('stage', $s));
        $openIds = $open->pluck('id');

        $reports = ClientReport::query()->whereBetween('report_date', [$from->toDateString(), $to->toDateString()])
            ->when(! $everyone, fn ($q) => $q->whereIn('rm_id', $rmIds ?: [0]))->get();
        $overdue = NextAction::where('status', 'open')->whereIn('opportunity_id', $openIds)->where('due_date', '<', today())->count();
        $requests = SalesRequest::query()->whereBetween('created_at', [$from, $to])->when(! $everyone, fn ($q) => $q->whereIn('submitted_by', $rmIds ?: [0]))->get();
        $decided = $requests->whereNotNull('decided_at');
        $workingDays = $this->workingDays($from, min($to, now()->endOfDay()));
        $activeRms = $scope->where('is_active', true)->where('role', User::ROLE_RM);

        return [
            'flow' => app(BusinessFlow::class)->build($all->when($filters['stage'], fn ($c, $s) => $c->where('stage', $s))),
            'pipeline' => collect($filters['lot'] !== null ? [$filters['lot']] : [1, 2, 0])->mapWithKeys(fn (int $lot) => [$lot => collect(SalesPipeline::STAGES)->map(fn ($label, $stage) => [
                'label' => $label,
                'count' => $open->where('lot', $lot)->where('stage', $stage)->count(),
                'value' => (int) $open->where('lot', $lot)->where('stage', $stage)->sum('estimated_value_minor'),
            ])])->filter(fn ($stages, $lot) => $lot !== 0 || $stages->sum('count') > 0),
            'conversion' => $this->conversion($all),
            'daysInStage' => collect(SalesPipeline::STAGES)->map(fn ($label, $stage) => ($g = $open->where('stage', $stage))->isEmpty() ? null : round($g->avg(fn ($o) => $o->daysInStage()), 1)),
            'waiting' => collect(SalesPipeline::STATUSES)->map(fn ($label, $status) => $open->where('status', $status)->count()),
            'outcomes' => collect(SalesPipeline::OUTCOMES)->map(fn ($label, $outcome) => $all->where('outcome', $outcome)->count()),
            'headline' => [
                'open' => $open->count(),
                'value' => (int) $open->sum('estimated_value_minor'),
                'stale' => $open->filter->isStale()->count(),
                'overdue' => $overdue,
                'no_activity_30' => $open->filter(fn ($o) => ! $o->last_activity_at || $o->last_activity_at->lt(now()->subDays(30)))->count(),
                'orphans' => $open->filter->needsReassignment()->count(),
                'unclassified' => $open->where('lot', 0)->count(),
                'go_no_go' => $open->where('go_no_go', 'pending')->count(),
                'won' => $all->where('outcome', SalesPipeline::WON)->filter(fn ($o) => $o->won_at?->between($from, $to))->count(),
                'reports' => $reports->count(),
                'reports_expected' => $activeRms->count() * $workingDays * self::REPORTS_PER_RM_PER_DAY,
                'quality' => $this->quality($reports),
            ],
            'requests' => [
                'by_type' => collect(SalesRequest::TYPES)->map(fn ($label, $type) => collect(SalesRequest::STATUSES)->map(fn ($l, $status) => $requests->where('type', $type)->where('status', $status)->count())),
                'turnaround_hours' => $decided->isEmpty() ? null : round($decided->avg(fn ($r) => $r->submitted_at?->diffInHours($r->decided_at) ?? 0), 1),
                'closings_by_reason' => $requests->where('type', 'closing')->where('status', 'approved')->countBy(fn ($r) => $r->data['reason_label'] ?? 'Other'),
                'pending' => SalesRequest::pending()->when(! $everyone, fn ($q) => $q->whereIn('submitted_by', $rmIds ?: [0]))->count(),
            ],
            'supervisors' => $this->bySupervisor($scope, $open, $reports, $workingDays),
            'rms' => $this->byRm($activeRms, $open, $reports, $workingDays, $from, $to),
            'accounts' => $filters['rm_id'] ? $open->sortBy(fn ($o) => $o->last_activity_at?->timestamp ?? 0)->values() : collect(),
            'workingDays' => $workingDays,
        ];
    }

    /**
     * Of the opportunities that reached a stage, the share that reached the next one (from the stage history).
     *
     * @param  Collection<int, Opportunity>  $all
     * @return Collection<string, array{reached: int, next: ?float}>
     */
    private function conversion(Collection $all): Collection
    {
        $order = array_keys(SalesPipeline::STAGES);
        $furthest = OpportunityStageHistory::whereIn('opportunity_id', $all->pluck('id'))->get(['opportunity_id', 'to_stage'])
            ->groupBy('opportunity_id')->map(fn ($rows) => $rows->max(fn ($r) => (int) array_search($r->to_stage, $order, true)));
        $reached = collect($order)->mapWithKeys(fn ($stage, $i) => [$stage => $furthest->filter(fn ($max) => $max >= $i)->count()]);

        return $reached->map(fn ($count, $stage) => [
            'reached' => $count,
            'next' => ($nextStage = SalesPipeline::nextStage($stage)) && $count > 0 ? round($reached[$nextStage] / $count * 100, 1) : null,
        ]);
    }

    /**
     * A report's quality: the share of the structured fields filled (activity outcome, contact, a next action with a
     * date, a summary of 20+ characters), as a percentage over the reports.
     *
     * @param  Collection<int, ClientReport>  $reports
     */
    private function quality(Collection $reports): ?int
    {
        if ($reports->isEmpty()) {
            return null;
        }

        return (int) round($reports->avg(fn (ClientReport $r) => collect([
            $r->activity_outcome !== null,
            $r->contact_id !== null || filled($r->contact_person),
            filled($r->next_action) && $r->follow_up_date !== null && $r->follow_up_date->gt($r->report_date),
            mb_strlen((string) $r->outcome) >= 20,
        ])->filter()->count() / 4 * 100));
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function bySupervisor(Collection $scope, Collection $open, Collection $reports, int $workingDays): Collection
    {
        return $scope->where('role', User::ROLE_SUPERVISOR)->where('is_active', true)->map(function (User $supervisor) use ($scope, $open, $reports, $workingDays) {
            $ids = $scope->filter(fn ($u) => $u->id === $supervisor->id || $u->supervisor_id === $supervisor->id)->pluck('id');
            $theirs = $open->filter(fn ($o) => $ids->contains($o->ownerRmId()));
            $theirReports = $reports->whereIn('rm_id', $ids);

            return [
                'supervisor' => $supervisor,
                'rms' => $scope->where('supervisor_id', $supervisor->id)->where('is_active', true)->count(),
                'open' => $theirs->count(),
                'stale' => $theirs->filter->isStale()->count(),
                'reports' => $theirReports->count(),
                'expected' => $scope->where('supervisor_id', $supervisor->id)->where('is_active', true)->count() * $workingDays * self::REPORTS_PER_RM_PER_DAY,
                'quality' => $this->quality($theirReports),
            ];
        })->sortByDesc('open')->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function byRm(Collection $rms, Collection $open, Collection $reports, int $workingDays, Carbon $from, Carbon $to): Collection
    {
        $targets = RmTarget::whereIn('user_id', $rms->pluck('id'))->where('period_start', '<=', $to->toDateString())->where('period_end', '>=', $from->toDateString())->get()->groupBy('user_id');
        $lsos = Lso::whereIn('user_id', $rms->pluck('id'))->whereBetween('issue_date', [$from->toDateString(), $to->toDateString()])->where('status', '!=', Lso::STATUS_CANCELLED)->get()->groupBy('user_id');

        return $rms->map(function (User $rm) use ($open, $reports, $workingDays, $targets, $lsos) {
            $theirs = $open->filter(fn ($o) => $o->ownerRmId() === $rm->id);
            $theirReports = $reports->where('rm_id', $rm->id);
            $target = $targets->get($rm->id, collect());

            return [
                'rm' => $rm,
                'open' => $theirs->count(),
                'value' => (int) $theirs->sum('estimated_value_minor'),
                'stale' => $theirs->filter->isStale()->count(),
                'reports' => $theirReports->count(),
                'expected' => $workingDays * self::REPORTS_PER_RM_PER_DAY,
                'quality' => $this->quality($theirReports),
                'target_value' => (int) $target->where('type', RmTarget::TYPE_MONETARY)->sum('target_amount_minor'),
                'target_count' => (int) $target->where('type', RmTarget::TYPE_COUNT)->sum('target_count'),
                'actual_value' => (int) $lsos->get($rm->id, collect())->sum('original_amount_minor'),
                'actual_count' => $lsos->get($rm->id, collect())->count(),
            ];
        })->sortByDesc('open')->values();
    }

    private function workingDays(Carbon $from, Carbon $to): int
    {
        $days = 0;
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $days += $day->isWeekday() ? 1 : 0;
        }

        return $days;
    }
}
