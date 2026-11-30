<?php

namespace App\Services;

use App\Models\JobOrder;
use App\Support\ExecutionPipeline;
use Illuminate\Support\Collection;

/**
 * The execution dashboard's operational figures (2026-11-30, Prompt v2 section 9): job orders by stage and status,
 * physical progress (stages done, collections against planned), operational stalls, time to assign, time in stage,
 * the documentation backlog and SLA breaches, by Execution Manager. Money is the Finance panel's job, not this one.
 */
class ExecutionDashboard
{
    /**
     * @param  array{kind: string, manager_id: string, from: string, to: string}  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters): array
    {
        $jobOrders = JobOrder::query()
            ->with(['stateCorporation', 'governmentEntity', 'rm.supervisor', 'executionManager', 'history'])->withCount('collections')
            ->when($filters['kind'] === OrderBook::SALE, fn ($q) => $q->where('lot', 1))
            ->when($filters['kind'] === OrderBook::DISPOSAL, fn ($q) => $q->where('lot', 2))
            ->when($filters['manager_id'], fn ($q, $v) => $q->where('execution_manager_id', $v))
            ->when($filters['from'], fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($filters['to'], fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->get();

        $open = $jobOrders->filter->isOpen();
        $assigned = $jobOrders->whereNotNull('assigned_at');

        return [
            'jobOrders' => $jobOrders->sort(fn ($a, $b) => ($b->isStalled() <=> $a->isStalled()) ?: ($a->created_at <=> $b->created_at))->values(),
            'totals' => [
                'count' => $jobOrders->count(),
                'new' => $open->where('stage', ExecutionPipeline::RECEIVED)->count(),
                'unassigned' => $open->whereNull('execution_manager_id')->count(),
                'in_progress' => $jobOrders->where('status', 'in_progress')->count(),
                'on_hold' => $jobOrders->where('status', 'on_hold')->count(),
                'completed' => $jobOrders->where('status', 'completed')->count(),
                'closed' => $jobOrders->whereIn('status', ['cancelled', 'returned_to_sales'])->count(),
                'stalled' => $jobOrders->filter->isStalled()->count(),
                'sla_breaches' => $this->breaches($open)->count(),
                'doc_backlog' => $this->documentBacklog($open)->count(),
                'collections' => (int) $jobOrders->sum('collections_count'),
                'planned_collections' => (int) $jobOrders->sum('planned_collections'),
                'days_to_assign' => $assigned->isEmpty() ? null : round($assigned->avg(fn ($j) => $j->created_at->diffInHours($j->assigned_at)) / 24, 1),
                'days_in_stage' => $open->isEmpty() ? null : round($open->avg(fn ($j) => $j->daysInStage()), 1),
            ],
            'byStage' => collect(ExecutionPipeline::STAGES)->map(fn (array $stages, int $lot) => collect($stages)->map(fn (string $label, string $key) => [
                'label' => $label,
                'count' => $open->where('lot', $lot)->where('stage', $key)->count() + ($key === ExecutionPipeline::FINANCE_HANDOFF ? $jobOrders->where('lot', $lot)->where('status', 'completed')->count() : 0),
            ])),
            'byManager' => $jobOrders->groupBy(fn ($j) => $j->execution_manager_id ?? 0)->map(fn (Collection $g) => [
                'manager' => $g->first()->executionManager,
                'open' => $g->filter->isOpen()->count(),
                'stalled' => $g->filter->isStalled()->count(),
                'completed' => $g->where('status', 'completed')->count(),
                'days_in_stage' => $g->filter->isOpen()->isEmpty() ? null : round($g->filter->isOpen()->avg(fn ($j) => $j->daysInStage()), 1),
            ])->sortByDesc('open')->values(),
        ];
    }

    /**
     * Past the required start date and still waiting at "Job order received", or stalled.
     *
     * @param  Collection<int, JobOrder>  $open
     * @return Collection<int, JobOrder>
     */
    private function breaches(Collection $open): Collection
    {
        return $open->filter(fn (JobOrder $j) => $j->isStalled() || ($j->start_date?->lt(today()) && $j->stage === ExecutionPipeline::RECEIVED));
    }

    /**
     * Open job orders at a stage that needs a document, with none attached yet.
     *
     * @param  Collection<int, JobOrder>  $open
     * @return Collection<int, JobOrder>
     */
    private function documentBacklog(Collection $open): Collection
    {
        return $open->filter(fn (JobOrder $j) => (ExecutionPipeline::EXIT_REQUIREMENTS[$j->stage] ?? null) === 'document'
            && ! $j->history->where('to_stage', $j->stage)->whereNotNull('document_path')->count());
    }
}
