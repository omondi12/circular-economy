<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The Finance figures (read only, from payments and revenue Finance confirmed): each order's value, what has been
 * collected, the balance and whether payment has stalled. Shared by the execution dashboard's Finance panel and the
 * admin dashboard's Finance pipeline row (2026-12-02) so both always agree.
 */
class FinanceSummary
{
    /**
     * An order not fully paid this many days after it was issued, with nothing collected, has stalled.
     */
    public const STALE_DAYS = 30;

    public function __construct(private readonly OrderBook $book) {}

    /**
     * Every order with its Finance position.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function orders(): Collection
    {
        return $this->book->rows()->map(fn (array $o) => $this->position($o));
    }

    /**
     * The totals over orders, cancelled ones counted apart.
     *
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array{count: int, value: int, received: int, balance: int, pct: ?float, cancelled: int, stale: int, executed: int, earned: int}
     */
    public function totals(Collection $orders): array
    {
        $live = $orders->reject(fn ($o) => $o['cancelled']);

        return $this->sums($live) + [
            'cancelled' => $orders->where('cancelled', true)->count(),
            'stale' => $live->where('stale', true)->count(),
            'executed' => $live->where('executed', true)->count(),
            'earned' => (int) $live->sum('earned'),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $orders
     * @return array{count: int, value: int, received: int, balance: int, pct: ?float}
     */
    public function sums(Collection $orders): array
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
     * An order with the share of its value collected, the balance, how long since it was issued, and its supervisor
     * (the RM's supervisor, or the RM when they lead the team).
     *
     * @param  array<string, mixed>  $o  an OrderBook row
     * @return array<string, mixed>
     */
    private function position(array $o): array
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
}
