<?php

namespace App\Services;

use App\Models\ClientReport;
use App\Models\Collection;
use App\Models\GovernmentEntity;
use App\Models\JobOrder;
use App\Models\Lso;
use App\Models\Opportunity;
use App\Models\ServiceOrder;
use App\Models\StateCorporation;
use App\Support\ExecutionPipeline;
use App\Support\SalesPipeline;
use Illuminate\Support\Collection as Items;
use Illuminate\Support\Facades\DB;

/**
 * Gives every client a pipeline stage (2026-11-30, Prompt v2 section 12). Safe to run again: clients and orders
 * already done are skipped.
 *
 * 1. Clients with reports: an opportunity per lot reported, at the stage mapped from the latest report.
 * 2. Every other client, state corporation or government entity: Prospecting, lot to be confirmed, low confidence.
 * 3. LSOs: linked to their client's Lot 1 opportunity, which is then Won.
 * 4. Service orders: linked through their collections when those name one client (Lot 2, Won); otherwise left for
 *    the matching queue.
 * 5. Legacy job orders: every existing LSO and service order, and every client already reported at an execution
 *    stage, gets a job order in execution (flagged legacy) so execution starts from the real orders; their
 *    collections move onto it.
 */
class PipelineBackfill
{
    /**
     * A new client's first opportunity, so no client is ever without a stage.
     */
    public function ensureOpportunity(StateCorporation|GovernmentEntity $client): void
    {
        if ($client->opportunities()->exists()) {
            return;
        }

        $this->newOpportunity($client, 0)->moveTo(
            ['stage' => SalesPipeline::PROSPECTING, 'status' => SalesPipeline::ACTIVE],
            'system',
            'New client',
        );
    }

    /**
     * @return array{from_reports: int, without_reports: int, lsos_linked: int, lsos_unmatched: int, service_orders_linked: int, service_orders_unmatched: int, legacy_job_orders: int}
     */
    public function run(): array
    {
        return DB::transaction(fn () => [
            'from_reports' => $this->fromReports(),
            'without_reports' => $this->withoutReports(),
            ...$this->linkLsos(),
            ...$this->linkServiceOrders(),
            'legacy_job_orders' => $this->legacyJobOrders(),
        ]);
    }

    /**
     * The checks that prove it worked: every client has an opportunity, and the stage counts add up.
     *
     * @return array{clients: int, clients_without_stage: int, opportunities: int, by_stage: array<string, int>, by_outcome: array<string, int>, by_lot: array<int, int>, low_confidence: int, review_stage: int, lsos_unlinked: int, service_orders_unlinked: int}
     */
    public function verify(): array
    {
        $opportunities = Opportunity::query()->get(['id', 'lot', 'stage', 'outcome', 'migrated_stage_confidence', 'review_stage']);

        return [
            'clients' => StateCorporation::count() + GovernmentEntity::count(),
            'clients_without_stage' => StateCorporation::doesntHave('opportunities')->count() + GovernmentEntity::doesntHave('opportunities')->count(),
            'opportunities' => $opportunities->count(),
            'by_stage' => $opportunities->whereNull('outcome')->countBy('stage')->all(),
            'by_outcome' => $opportunities->whereNotNull('outcome')->countBy('outcome')->all(),
            'by_lot' => $opportunities->countBy('lot')->all(),
            'low_confidence' => $opportunities->where('migrated_stage_confidence', 'low')->count(),
            'review_stage' => $opportunities->where('review_stage', true)->count(),
            'lsos_unlinked' => Lso::whereNull('opportunity_id')->count(),
            'service_orders_unlinked' => ServiceOrder::whereNull('opportunity_id')->count(),
        ];
    }

    private function fromReports(): int
    {
        $created = 0;
        $byClient = ClientReport::query()->whereNull('opportunity_id')->orderByDesc('report_date')->orderByDesc('id')->get()->groupBy('state_corporation_id');

        foreach ($byClient as $clientId => $reports) {
            $client = StateCorporation::find($clientId);
            if (! $client) {
                continue;
            }

            // Reports before 27 Nov have no lot: they go with the client's first lot reported, or stay "to be confirmed"
            $lots = $reports->pluck('lot')->filter()->unique()->sort()->values();
            $lots = $lots->isEmpty() ? collect([0]) : $lots;

            foreach ($lots as $index => $lot) {
                $existing = $client->opportunities()->where('lot', $lot)->first();
                if ($existing?->reports()->exists()) {
                    continue;
                }

                // A client added after the switch already has an untouched "to be confirmed" opportunity: reuse it
                $existing ??= $index === 0 ? $client->opportunities()->where('lot', 0)->whereNull('outcome')->doesntHave('reports')->first() : null;

                $group = $reports->filter(fn (ClientReport $r) => (int) $r->lot === $lot || ($index === 0 && ! $r->lot))->values();
                $this->openFromReports($client, (int) $lot, $group, $existing);
                $created++;
            }
        }

        return $created;
    }

    /**
     * @param  Items<int, ClientReport>  $reports  newest first
     */
    private function openFromReports(StateCorporation $client, int $lot, Items $reports, ?Opportunity $existing): void
    {
        $latest = $reports->first();
        $map = SalesPipeline::fromLegacy($latest->stage, (string) $latest->current_stage);

        // "Awaiting response" keeps the stage of the report before it
        if ($map['stage'] === null) {
            $earlier = $reports->skip(1)->map(fn (ClientReport $r) => SalesPipeline::fromLegacy($r->stage, (string) $r->current_stage)['stage'])->filter()->first();
            $map['stage'] = $earlier ?? SalesPipeline::PROSPECTING;
        }

        $opportunity = $existing ?? $this->newOpportunity($client, $lot);
        $opportunity->fill([
            'lot' => $lot,
            'go_no_go' => $map['go_no_go'],
            'review_stage' => $map['review'],
            'migrated_stage_confidence' => 'high',
            'legacy_stage' => $latest->stageLine(),
            'legacy_execution_stage' => $map['execution'],
            'last_activity_at' => $latest->report_date,
        ]);
        $opportunity->moveTo(
            ['stage' => $map['stage'], 'status' => $map['status'], 'outcome' => $map['outcome']],
            'migration',
            'From the latest report ('.$latest->report_date?->format('j M Y').'): '.$latest->stageLine(),
        );

        ClientReport::whereIn('id', $reports->pluck('id'))->update(['opportunity_id' => $opportunity->id]);
    }

    private function withoutReports(): int
    {
        $created = 0;

        foreach ([StateCorporation::doesntHave('opportunities')->get(), GovernmentEntity::doesntHave('opportunities')->get()] as $clients) {
            foreach ($clients as $client) {
                $opportunity = $this->newOpportunity($client, 0);
                $opportunity->migrated_stage_confidence = 'low';
                $opportunity->moveTo(['stage' => SalesPipeline::PROSPECTING, 'status' => SalesPipeline::ACTIVE], 'migration', 'No reports yet');
                $created++;
            }
        }

        return $created;
    }

    /**
     * @return array{lsos_linked: int, lsos_unmatched: int}
     */
    private function linkLsos(): array
    {
        $linked = $unmatched = 0;

        foreach (Lso::whereNull('opportunity_id')->get() as $lso) {
            $client = $lso->state_corporation_id ? StateCorporation::find($lso->state_corporation_id)
                : GovernmentEntity::find($lso->institution_id ?? $lso->state_department_id ?? $lso->ministry_id);

            if (! $client) {
                $unmatched++;

                continue;
            }

            $lso->update(['opportunity_id' => $this->win($client, 1, 'LSO '.$lso->reference_number)->id]);
            $linked++;
        }

        return ['lsos_linked' => $linked, 'lsos_unmatched' => $unmatched];
    }

    /**
     * A service order names its customer only in text, so it is matched through the collections attached to it.
     *
     * @return array{service_orders_linked: int, service_orders_unmatched: int}
     */
    private function linkServiceOrders(): array
    {
        $linked = $unmatched = 0;

        foreach (ServiceOrder::whereNull('opportunity_id')->get() as $order) {
            $clients = Collection::where('service_order_id', $order->id)->get()
                ->map(fn (Collection $c) => $c->state_corporation_id ? 'sc:'.$c->state_corporation_id
                    : (($id = $c->institution_id ?? $c->state_department_id ?? $c->ministry_id) ? 'ge:'.$id : null))
                ->filter()->unique()->values();

            if ($clients->count() !== 1) {
                $unmatched++;

                continue;
            }

            [$kind, $id] = explode(':', $clients->first());
            $client = $kind === 'sc' ? StateCorporation::find($id) : GovernmentEntity::find($id);
            if (! $client) {
                $unmatched++;

                continue;
            }

            $order->update(['opportunity_id' => $this->win($client, 2, 'service order '.$order->reference_number)->id]);
            $linked++;
        }

        return ['service_orders_linked' => $linked, 'service_orders_unmatched' => $unmatched];
    }

    /**
     * The client's opportunity for the lot, Won: an existing one, the "to be confirmed" one taking the lot, or new.
     */
    private function win(StateCorporation|GovernmentEntity $client, int $lot, string $order): Opportunity
    {
        $opportunity = $client->opportunities()->where('lot', $lot)->first()
            ?? $client->opportunities()->where('lot', 0)->first()
            ?? $this->newOpportunity($client, $lot);

        if ($opportunity->outcome === SalesPipeline::WON && $opportunity->lot === $lot) {
            return $opportunity;
        }

        $opportunity->lot = $lot;
        $opportunity->migrated_stage_confidence ??= 'high';
        $opportunity->moveTo(
            ['stage' => SalesPipeline::CLOSING, 'status' => SalesPipeline::ACTIVE, 'outcome' => SalesPipeline::WON],
            'migration',
            'Has an order: '.$order,
        );

        return $opportunity;
    }

    private function legacyJobOrders(): int
    {
        $created = 0;
        $make = function (array $fields, ?Opportunity $opportunity) use (&$created) {
            $client = $opportunity?->client();
            $jobOrder = JobOrder::create([
                'number' => JobOrder::nextNumber(),
                'opportunity_id' => $opportunity?->id,
                'state_corporation_id' => $opportunity?->state_corporation_id,
                'government_entity_id' => $opportunity?->government_entity_id,
                'legacy' => true,
                'stage_changed_at' => now(),
                ...$fields,
            ]);
            $jobOrder->history()->create(['to_stage' => $jobOrder->stage, 'to_status' => $jobOrder->status, 'note' => 'Migrated from the order already recorded'.($client ? ' for '.$client->name : ''), 'created_at' => now()]);
            Collection::where(fn ($q) => $q->when($jobOrder->lso_id, fn ($w) => $w->orWhere('lso_id', $jobOrder->lso_id))->when($jobOrder->service_order_id, fn ($w) => $w->orWhere('service_order_id', $jobOrder->service_order_id)))
                ->when(! $jobOrder->lso_id && ! $jobOrder->service_order_id, fn ($q) => $q->whereRaw('1 = 0'))
                ->whereNull('job_order_id')->update(['job_order_id' => $jobOrder->id]);
            $created++;
        };

        foreach (Lso::whereNotIn('id', JobOrder::whereNotNull('lso_id')->select('lso_id'))->with('opportunity')->get() as $lso) {
            $done = $lso->status === Lso::STATUS_FULLY_PAID;
            $make([
                'lot' => 1, 'rm_id' => $lso->user_id, 'lso_id' => $lso->id, 'reference' => $lso->reference_number, 'reference_date' => $lso->issue_date,
                'value_minor' => (int) $lso->original_amount_minor, 'items' => $lso->description,
                'stage' => $done ? ExecutionPipeline::FINANCE_HANDOFF : ($lso->original_amount_minor > 0 ? ExecutionPipeline::AUCTION : ExecutionPipeline::LSO_REGISTERED),
                'status' => match ($lso->status) {
                    Lso::STATUS_FULLY_PAID => 'completed', Lso::STATUS_CANCELLED => 'cancelled', default => 'in_progress'
                },
                'completed_at' => $done ? now() : null,
            ], $lso->opportunity);
        }

        foreach (ServiceOrder::whereNotIn('id', JobOrder::whereNotNull('service_order_id')->select('service_order_id'))->with('opportunity')->get() as $order) {
            $hasCollections = Collection::where('service_order_id', $order->id)->exists();
            $make([
                'lot' => 2, 'rm_id' => $order->user_id, 'service_order_id' => $order->id, 'reference' => $order->reference_number, 'reference_date' => $order->order_date,
                'value_minor' => (int) $order->amount_minor, 'stage' => $hasCollections ? ExecutionPipeline::COLLECTION : ExecutionPipeline::LSO_REGISTERED, 'status' => 'in_progress',
            ], $order->opportunity);
        }

        $withJobOrder = JobOrder::whereNotNull('opportunity_id')->pluck('opportunity_id');
        foreach (Opportunity::whereNotNull('legacy_execution_stage')->where('lot', '>', 0)->whereNotIn('id', $withJobOrder)->get() as $opportunity) {
            $stage = ExecutionPipeline::FROM_LEGACY[$opportunity->legacy_execution_stage] ?? ExecutionPipeline::RECEIVED;
            $stage = array_key_exists($stage, ExecutionPipeline::STAGES[$opportunity->lot]) ? $stage : ExecutionPipeline::RECEIVED;
            $make(['lot' => $opportunity->lot, 'rm_id' => $opportunity->ownerRmId(), 'stage' => $stage, 'status' => 'in_progress', 'reference' => 'Legacy: '.$opportunity->legacy_stage], $opportunity);
        }

        return $created;
    }

    private function newOpportunity(StateCorporation|GovernmentEntity $client, int $lot): Opportunity
    {
        return new Opportunity([
            $client instanceof StateCorporation ? 'state_corporation_id' : 'government_entity_id' => $client->id,
            'lot' => $lot,
        ]);
    }
}
