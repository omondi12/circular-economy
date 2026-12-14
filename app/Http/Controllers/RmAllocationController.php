<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RandomAllocation;
use App\Services\RmAllocation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * RM allocation (2026-11-03, per the boss): the rules check (no RM above 7 accounts) and the random allocation of the
 * accounts nobody works. For whoever allocates RMs (User::canAllocateRms()).
 */
class RmAllocationController extends Controller
{
    public function index(RmAllocation $allocation, RandomAllocation $random): View
    {
        abort_unless(Auth::user()->canAllocateRms(), 403);

        $holdings = $allocation->holdings();
        $rmNames = User::query()->whereIn('id', $holdings->filter()->unique()->values())->get()->keyBy('id');

        return view('admin.allocation.index', [
            'check' => $allocation->check(),
            'counties' => $allocation->counties(),
            'holders' => $holdings->map(fn ($rmId) => $rmId ? $rmNames[$rmId] ?? null : null),
            'unallocated' => $random->unallocated()->countBy('kind'),
        ]);
    }

    /**
     * The random allocation of the accounts nobody works, as a plan (nothing moves yet). Another draw gives a new seed.
     */
    public function random(Request $request, RandomAllocation $allocation): View
    {
        abort_unless(Auth::user()->canAllocateRms(), 403);
        $seed = ctype_digit((string) $request->query('seed')) ? (int) $request->query('seed') : random_int(1, 2_000_000_000);

        return view('admin.allocation.random', ['seed' => $seed, 'plan' => $allocation->plan($seed), 'rmCount' => $allocation->rms()->count()]);
    }

    public function applyRandom(Request $request, RandomAllocation $allocation): RedirectResponse
    {
        abort_unless(Auth::user()->canAllocateRms(), 403);
        $seed = (int) $request->validate(['seed' => ['required', 'integer', 'min:1']])['seed'];
        $done = $allocation->apply($seed);

        return redirect()->route('admin.allocation.index')->with('status', "{$done} unallocated ".($done === 1 ? 'account' : 'accounts').' allocated to RMs at random.');
    }
}
