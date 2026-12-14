<?php

namespace App\Services;

use App\Models\StateCorporation;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The allocation rules check (2026-11-03, the boss): no RM has more than 7 accounts, a County Government counting the
 * same as a parastatal. It shows every break of the rule, the RMs with nothing and the clients nobody holds.
 * Supervisors' areas and team balancing went with the supervisors (2026-12-14).
 */
class RmAllocation
{
    public const MAX_ACCOUNTS = 7;

    public const COUNTY_CLASSIFICATION = 'County Government';

    /**
     * @return Collection<int, StateCorporation>
     */
    public function counties(): Collection
    {
        return StateCorporation::query()->where('classification', self::COUNTY_CLASSIFICATION)->orderBy('name')->get();
    }

    /**
     * Every break of the allocation rules.
     *
     * @return array{rms: Collection, over: Collection, empty: Collection, unassigned: Collection}
     */
    public function check(): array
    {
        $holdings = $this->holdings();
        $rms = User::assignableRms()->orderBy('name')->get();
        $countyIds = $this->counties()->pluck('id')->flip();
        $names = StateCorporation::query()->pluck('name', 'id');

        $rmRows = $rms->map(function (User $rm) use ($holdings, $countyIds) {
            $mine = $holdings->filter(fn ($rmId) => $rmId === $rm->id)->keys();

            return ['rm' => $rm, 'accounts' => $mine->count(), 'counties' => $mine->filter(fn ($id) => $countyIds->has($id))->count()];
        });

        return [
            'rms' => $rmRows,
            'over' => $rmRows->where('accounts', '>', self::MAX_ACCOUNTS)->sortByDesc('accounts')->values(),
            'empty' => $rmRows->where('accounts', 0)->values(),
            'unassigned' => $holdings->filter(fn ($rmId) => $rmId === null)->keys()->map(fn ($id) => $names[$id])->sort()->values(),
        ];
    }

    /**
     * Who covers each client now (the direct assignment, else its state department's RM).
     *
     * @return Collection<int, ?int> client id => RM id
     */
    public function holdings(): Collection
    {
        return StateCorporation::query()->with('ministry.parent')->get()
            ->mapWithKeys(fn (StateCorporation $c) => [$c->id => $c->effectiveAssignedRmId()]);
    }
}
