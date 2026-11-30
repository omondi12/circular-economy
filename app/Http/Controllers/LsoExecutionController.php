<?php

namespace App\Http\Controllers;

use App\Models\Opportunity;
use App\Models\User;
use App\Services\BusinessFlow;
use App\Services\ExecutionDashboard;
use App\Services\OrderBook;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The execution dashboard (2026-11-30, Prompt v2 section 9; was "LSO execution"): has the work been physically
 * delivered? Job orders by execution stage and Execution Manager, with progress measured in stages and collections
 * and "stalled" meaning no stage movement (ExecutionDashboard). Money is a separate, read-only Finance panel: order
 * value, collected and balance from payments Finance confirmed (OrderBook), where "payment stalled" lives. The sales
 * pipeline moved to the sales dashboard. The originating RM and supervisor show only as attribution.
 */
class LsoExecutionController extends Controller
{
    /**
     * An order not fully executed this many days after it was issued, with nothing collected, has stalled.
     */
    public const STALE_DAYS = 30;

    public function index(Request $request, OrderBook $book, ExecutionDashboard $dashboard, BusinessFlow $flow): View
    {
        $filters = $this->filters($request);
        $orders = $book->rows()->map(fn (array $o) => $this->execution($o));

        $orders = $orders
            ->when($filters['kind'], fn ($c) => $c->where('kind', $filters['kind']))
            ->when($filters['from'], fn ($c) => $c->filter(fn ($o) => $o['date'] && $o['date']->toDateString() >= $filters['from']))
            ->when($filters['to'], fn ($c) => $c->filter(fn ($o) => $o['date'] && $o['date']->toDateString() <= $filters['to']))
            ->sort(fn ($a, $b) => ($b['stale'] <=> $a['stale']) ?: ($b['outstanding'] <=> $a['outstanding']) ?: (($b['date']?->timestamp ?? 0) <=> ($a['date']?->timestamp ?? 0)))
            ->values();
        $live = $orders->reject(fn ($o) => $o['cancelled']);

        return view('lso-execution.index', [
            ...$dashboard->build($filters),
            'flow' => $flow->build(Opportunity::with(Opportunity::listRelations())->get(), allJobOrders: true),
            'orders' => $orders,
            'total' => $this->sums($live) + [
                'cancelled' => $orders->where('cancelled', true)->count(),
                'stale' => $live->where('stale', true)->count(),
                'executed' => $live->where('executed', true)->count(),
                'earned' => (int) $live->sum('earned'),
            ],
            'statuses' => $orders->groupBy('status')->map(fn (Collection $g, string $s) => ['status' => $s] + $this->sums($g))->sortByDesc('count')->values(),
            'filters' => $filters,
            'managers' => User::whereIn('role', [User::ROLE_EXECUTION_MANAGER, User::ROLE_HEAD_OF_OPERATIONS])->orderBy('name')->pluck('name', 'id'),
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
     * @return array{kind: string, manager_id: string, from: string, to: string}
     */
    private function filters(Request $request): array
    {
        $date = fn (string $k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query($k)) ? (string) $request->query($k) : '';

        return [
            'kind' => array_key_exists((string) $request->query('kind'), OrderBook::KINDS) ? (string) $request->query('kind') : '',
            'manager_id' => ctype_digit((string) $request->query('manager_id')) ? (string) $request->query('manager_id') : '',
            'from' => $date('from'),
            'to' => $date('to'),
        ];
    }
}
