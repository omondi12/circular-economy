<?php

namespace App\Services;

use App\Models\JobOrder;
use App\Models\Opportunity;
use App\Models\SalesRequest;
use App\Support\ExecutionPipeline;
use App\Support\SalesPipeline;
use Illuminate\Support\Collection;

/**
 * The business flow from contact to Finance (2026-11-30, the boss's pictorial dashboard): where every opportunity
 * and job order stands now, in six steps, counted from the records (never estimated):
 *
 * Contact established → Client qualified → Business opportunity identified → Handover → Execution → Finance
 *
 * "Qualified" is the pipeline immediately before execution (Opportunity::isQualified()): not business secured.
 */
class BusinessFlow
{
    /**
     * @param  Collection<int, Opportunity>  $opportunities  the opportunities in scope (eager-load listRelations)
     * @param  bool  $allJobOrders  count every job order (execution view), or only those of these opportunities
     * @return array{steps: list<array{key: string, label: string, hint: string, count: int}>, qualified: Collection<int, array<string, mixed>>}
     */
    public function build(Collection $opportunities, bool $allJobOrders = false): array
    {
        $open = $opportunities->filter->isOpen();
        $index = fn (Opportunity $o) => SalesPipeline::stageIndex($o->stage);
        $pendingJobOrders = SalesRequest::pending()->where('type', 'job_order')->whereIn('opportunity_id', $open->pluck('id'))->get()->keyBy('opportunity_id');

        $jobOrders = JobOrder::query()->when(! $allJobOrders, fn ($q) => $q->whereIn('opportunity_id', $opportunities->pluck('id')))->get();
        $qualified = $open->filter->isQualified();

        $steps = [
            ['key' => 'contact', 'label' => 'Contact established', 'hint' => 'Engaging, not yet qualified',
                'count' => $open->filter(fn ($o) => $index($o) >= 1 && ! $o->isQualified())->count()],
            ['key' => 'qualified', 'label' => 'Client qualified', 'hint' => 'Go given, negotiating',
                'count' => $qualified->filter(fn ($o) => $index($o) <= SalesPipeline::stageIndex(SalesPipeline::NEGOTIATION))->count()],
            ['key' => 'opportunity', 'label' => 'Business opportunity identified', 'hint' => 'Contracting or closing',
                'count' => $qualified->filter(fn ($o) => $index($o) >= SalesPipeline::stageIndex(SalesPipeline::CONTRACTING) && ! $pendingJobOrders->has($o->id))->count()],
            ['key' => 'handover', 'label' => 'Handover', 'hint' => 'Job order in approval, waiting for the Head of Operations, or just received',
                'count' => $pendingJobOrders->count() + $jobOrders->filter(fn ($j) => $j->status === 'in_progress' && ($j->stage === ExecutionPipeline::RECEIVED || ! $j->isAccepted()))->count()],
            ['key' => 'execution', 'label' => 'Execution', 'hint' => 'Job orders being delivered',
                'count' => $jobOrders->filter(fn ($j) => ($j->status === 'in_progress' && $j->stage !== ExecutionPipeline::RECEIVED && $j->isAccepted()) || $j->status === 'on_hold')->count()],
            ['key' => 'finance', 'label' => 'Finance', 'hint' => 'Handed to Finance',
                'count' => $jobOrders->where('status', 'completed')->count()],
        ];

        return [
            'steps' => $steps,
            'qualified' => $qualified->sortByDesc(fn ($o) => [$index($o), $o->last_activity_at?->timestamp ?? 0])->values()->map(fn (Opportunity $o) => [
                'opportunity' => $o,
                'client' => $o->client(),
                'readiness' => match (true) {
                    $pendingJobOrders->has($o->id) => 'Job order in approval',
                    $o->stage === SalesPipeline::CLOSING => 'Ready for the Job Order Form',
                    $o->stage === SalesPipeline::CONTRACTING => 'Award or LSO being secured',
                    default => 'Negotiating terms',
                },
            ]),
        ];
    }
}
