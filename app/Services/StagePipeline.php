<?php

namespace App\Services;

use App\Models\ClientReport;
use App\Models\User;
use App\Support\ClientReportOptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Where every reported client stands in its lot's pipeline (2026-11-29, the boss): each client counts once, at the
 * stage of its latest report (by report date). Per lot, every main stage in order with its sub-stages and the clients
 * at it. Reports logged before lots existed (2026-11-27) have no lot and stand at Negotiation; they are kept apart as
 * lot 0. On the LSO execution page.
 */
class StagePipeline
{
    /**
     * @param  ?int  $lot  only this lot (1 or 2), or every lot
     * @param  ?int  $supervisorId  only clients whose RM is this supervisor or on their team
     * @return array{clients: int, lots: list<array{lot: int, label: string, count: int, stages: list<array{key: string, number: int, label: string, count: int, document: ?string, subs: list<array{label: string, count: int}>, clients: list<array<string, mixed>>}>}>}
     */
    public function build(?int $lot = null, ?int $supervisorId = null): array
    {
        $today = today();
        $clients = ClientReport::query()
            ->with(['client:id,name', 'rm:id,name,role,supervisor_id', 'rm.supervisor:id,name'])
            ->orderByDesc('report_date')->orderByDesc('id')->get()
            ->unique('state_corporation_id')
            ->map(fn (ClientReport $r) => $this->standing($r, $today))
            ->when($supervisorId, fn (Collection $c) => $c->filter(fn ($s) => $s['supervisor']?->id === $supervisorId))
            ->values();

        $lots = collect([1, 2, 0])
            ->when($lot, fn (Collection $l) => $l->filter(fn (int $n) => $n === $lot))
            ->map(fn (int $n) => $this->lot($n, $clients->where('lot', $n)))
            ->reject(fn (array $l) => $l['lot'] === 0 && $l['count'] === 0)
            ->values();

        return ['clients' => (int) $lots->sum('count'), 'lots' => $lots->all()];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $clients
     * @return array{lot: int, label: string, count: int, stages: list<array<string, mixed>>}
     */
    private function lot(int $lot, Collection $clients): array
    {
        $pipeline = $lot === 0
            ? ['negotiation' => ClientReportOptions::PIPELINES[1]['negotiation']]
            : ClientReportOptions::PIPELINES[$lot];
        $number = 0;

        $stages = collect($pipeline)->map(function (array $stage, string $key) use ($clients, &$number) {
            $at = $clients->where('stage', $key)->sortByDesc(fn ($c) => $c['date']?->timestamp ?? 0)->values();
            $bySub = $at->countBy('sub');

            return [
                'key' => $key,
                'number' => ++$number,
                'label' => $stage['label'],
                'count' => $at->count(),
                'document' => ClientReportOptions::DOCUMENT_STAGES[$key] ?? null,
                'subs' => collect($stage['subs'])->map(fn (string $sub) => ['label' => $sub, 'count' => (int) ($bySub[$sub] ?? 0)])->all(),
                'clients' => $at->all(),
            ];
        })->values();

        return [
            'lot' => $lot,
            'label' => ClientReportOptions::LOTS[$lot] ?? 'Lot not recorded · reports logged before lots were added',
            'count' => $clients->count(),
            'stages' => $stages->all(),
        ];
    }

    /**
     * A client's standing from its latest report.
     *
     * @return array{report: ClientReport, client: mixed, rm: ?User, supervisor: ?User, lot: int, stage: string, sub: string, date: ?Carbon, days: ?int, next_action: ?string, follow_up: ?Carbon, document: bool}
     */
    private function standing(ClientReport $report, Carbon $today): array
    {
        $rm = $report->rm;

        return [
            'report' => $report,
            'client' => $report->client,
            'rm' => $rm,
            'supervisor' => $rm?->role === User::ROLE_SUPERVISOR ? $rm : $rm?->supervisor,
            'lot' => (int) ($report->lot ?? 0),
            'stage' => $report->stage ?? 'negotiation',
            'sub' => (string) $report->current_stage,
            'date' => $report->report_date,
            'days' => $report->report_date ? (int) $report->report_date->copy()->startOfDay()->diffInDays($today) : null,
            'next_action' => $report->next_action,
            'follow_up' => $report->follow_up_date,
            'document' => (bool) $report->document_path,
        ];
    }
}
