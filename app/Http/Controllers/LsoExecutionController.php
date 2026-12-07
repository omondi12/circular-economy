<?php

namespace App\Http\Controllers;

use App\Models\Opportunity;
use App\Models\User;
use App\Services\BusinessFlow;
use App\Services\ExecutionDashboard;
use App\Services\ExecutionService;
use App\Services\FinanceSummary;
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
    public const STALE_DAYS = FinanceSummary::STALE_DAYS;

    public function index(Request $request, FinanceSummary $finance, ExecutionDashboard $dashboard, BusinessFlow $flow, ExecutionService $jobOrders): View
    {
        $filters = $this->filters($request);
        $orders = $finance->orders();

        $orders = $orders
            ->when($filters['kind'], fn ($c) => $c->where('kind', $filters['kind']))
            ->when($filters['from'], fn ($c) => $c->filter(fn ($o) => $o['date'] && $o['date']->toDateString() >= $filters['from']))
            ->when($filters['to'], fn ($c) => $c->filter(fn ($o) => $o['date'] && $o['date']->toDateString() <= $filters['to']))
            ->sort(fn ($a, $b) => ($b['stale'] <=> $a['stale']) ?: ($b['outstanding'] <=> $a['outstanding']) ?: (($b['date']?->timestamp ?? 0) <=> ($a['date']?->timestamp ?? 0)))
            ->values();

        $viewer = $request->user();

        return view('lso-execution.index', [
            ...$dashboard->build($filters),
            // Signed-in Head of Operations or admin only: the key-only public view has no approvals
            'approvals' => $viewer && $jobOrders->canAssign($viewer) ? $jobOrders->approvalSummary() : null,
            'flow' => $flow->build(Opportunity::with(Opportunity::listRelations())->get(), allJobOrders: true),
            'orders' => $orders,
            'total' => $finance->totals($orders),
            'statuses' => $orders->groupBy('status')->map(fn (Collection $g, string $s) => ['status' => $s] + $finance->sums($g))->sortByDesc('count')->values(),
            'filters' => $filters,
            'managers' => User::whereIn('role', [User::ROLE_EXECUTION_MANAGER, User::ROLE_HEAD_OF_OPERATIONS])->orderBy('name')->pluck('name', 'id'),
        ]);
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
