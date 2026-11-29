<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OrderBook;
use App\Services\StagePipeline;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * LSO execution (2026-11-26, for the boss): how far each order has been executed, that is how much of its value has
 * been collected in payments Finance confirmed. The same orders as the Orders page (OrderBook): sale LSOs (Lot 1,
 * collected = confirmed payments) and disposal service orders (Lot 2, collected = confirmed revenue); by status,
 * supervisor and RM, with orders that have stalled. Every order by default (collecting runs past the month an order
 * was issued); any issue dates, a supervisor or a lot from the filters. On the boss's dashboard link.
 *
 * Above the orders, the stage pipeline (StagePipeline, 2026-11-29): where each reported client stands in its lot's
 * stages, with the clients at each stage. The supervisor and lot filters apply to it; the issue dates do not.
 */
class LsoExecutionController extends Controller
{
    /**
     * An order not fully executed this many days after it was issued, with nothing collected, has stalled.
     */
    public const STALE_DAYS = 30;

    public function index(Request $request, OrderBook $book, StagePipeline $pipeline): View
    {
        $filters = $this->filters($request);
        $orders = $book->rows()->map(fn (array $o) => $this->execution($o));
        $supervisors = User::query()->where('role', User::ROLE_SUPERVISOR)->orderBy('name')->get(['id', 'name']);

        $orders = $orders
            ->when($filters['kind'], fn ($c) => $c->where('kind', $filters['kind']))
            ->when($filters['supervisor_id'], fn ($c) => $c->filter(fn ($o) => (string) $o['supervisor']?->id === $filters['supervisor_id']))
            ->when($filters['from'], fn ($c) => $c->filter(fn ($o) => $o['date'] && $o['date']->toDateString() >= $filters['from']))
            ->when($filters['to'], fn ($c) => $c->filter(fn ($o) => $o['date'] && $o['date']->toDateString() <= $filters['to']))
            ->sort(fn ($a, $b) => ($b['stale'] <=> $a['stale']) ?: ($b['outstanding'] <=> $a['outstanding']) ?: (($b['date']?->timestamp ?? 0) <=> ($a['date']?->timestamp ?? 0)))
            ->values();
        $live = $orders->reject(fn ($o) => $o['cancelled']);

        return view('lso-execution.index', [
            'orders' => $orders,
            'total' => $this->sums($live) + [
                'cancelled' => $orders->where('cancelled', true)->count(),
                'stale' => $live->where('stale', true)->count(),
                'executed' => $live->where('executed', true)->count(),
                'earned' => (int) $live->sum('earned'),
            ],
            'statuses' => $orders->groupBy('status')->map(fn (Collection $g, string $s) => ['status' => $s] + $this->sums($g))->sortByDesc('count')->values(),
            'bySupervisor' => $live->groupBy(fn ($o) => $o['supervisor']?->id ?? 0)
                ->map(fn (Collection $g) => ['supervisor' => $g->first()['supervisor']] + $this->sums($g))
                ->sort(fn ($a, $b) => ($b['value'] <=> $a['value']) ?: ($b['count'] <=> $a['count']))->values(),
            'byRm' => $live->groupBy(fn ($o) => $o['rm_id'] ?? 0)
                ->map(fn (Collection $g) => ['rm' => $g->first()['rm'], 'supervisor' => $g->first()['supervisor']] + $this->sums($g))
                ->sort(fn ($a, $b) => ($b['value'] <=> $a['value']) ?: ($b['count'] <=> $a['count']))->values(),
            'pipeline' => $pipeline->build(
                match ($filters['kind']) {
                    OrderBook::SALE => 1, OrderBook::DISPOSAL => 2, default => null
                },
                $filters['supervisor_id'] !== '' ? (int) $filters['supervisor_id'] : null,
            ),
            'filters' => $filters,
            'supervisors' => $supervisors->pluck('name', 'id'),
        ]);
    }

    /**
     * An order with its execution: the share of its value collected, the balance, how long since it was issued, and
     * its supervisor (the RM's supervisor, or the RM when they lead the team).
     *
     * @param  array<string, mixed>  $o  an OrderBook row
     * @return array<string, mixed>
     */
    private function execution(array $o): array
    {
        $value = (int) $o['value'];
        $received = (int) $o['received'];
        $cancelled = in_array($o['status'], ['cancelled', 'rejected'], true);
        $executed = ! $cancelled && $value > 0 && $received >= $value;
        $days = $o['date'] ? (int) $o['date']->copy()->startOfDay()->diffInDays(today()) : null;
        $rm = $o['rm'];

        return $o + [
            'supervisor' => $rm?->role === User::ROLE_SUPERVISOR ? $rm : $rm?->supervisor,
            'balance' => max(0, $value - $received),
            'pct' => $value > 0 ? min(100, round($received / $value * 100, 1)) : null,
            'days' => $days,
            'cancelled' => $cancelled,
            'executed' => $executed,
            'stale' => ! $cancelled && ! $executed && $received === 0 && $days !== null && $days >= self::STALE_DAYS,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array{count: int, value: int, received: int, balance: int, pct: ?float}
     */
    private function sums(Collection $orders): array
    {
        $value = (int) $orders->sum('value');
        $received = (int) $orders->sum('received');

        return [
            'count' => $orders->count(),
            'value' => $value,
            'received' => $received,
            'balance' => (int) $orders->sum('balance'),
            'pct' => $value > 0 ? min(100, round($received / $value * 100, 1)) : null,
        ];
    }

    /**
     * @return array{kind: string, supervisor_id: string, from: string, to: string}
     */
    private function filters(Request $request): array
    {
        $date = fn (string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($k)) ? (string) $request->query($k) : '';

        return [
            'kind' => array_key_exists((string) $request->query('kind'), OrderBook::KINDS) ? (string) $request->query('kind') : '',
            'supervisor_id' => ctype_digit((string) $request->query('supervisor_id')) ? (string) $request->query('supervisor_id') : '',
            'from' => $date('from'),
            'to' => $date('to'),
        ];
    }
}
