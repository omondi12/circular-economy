<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\GovernmentEntity;
use App\Models\StateCorporation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Random allocation of the accounts nobody works (2026-12-02, the boss: after the government bodies were added, about
 * 376 accounts had no RM). An unallocated account is a client company or a government body (ministry, state department
 * or institution) with no RM, or held by a deactivated user. They are shuffled and dealt to the active RMs in a
 * supervisor's team, each going to the RM with the fewest accounts at that moment (ties drawn at random), so the load
 * evens out. The plan is shown first and applied only on confirmation; the seed makes the confirmed plan the one shown.
 */
class RandomAllocation
{
    /**
     * The accounts with no working holder.
     *
     * @return Collection<int, array{key: string, client: StateCorporation|GovernmentEntity, kind: string, from: ?User}>
     */
    public function unallocated(): Collection
    {
        $active = User::query()->where('is_active', true)->pluck('id')->flip();
        $users = User::query()->get(['id', 'name', 'is_active'])->keyBy('id');
        $levels = [GovernmentEntity::LEVEL_MINISTRY => 'Ministry', GovernmentEntity::LEVEL_STATE_DEPARTMENT => 'State department', GovernmentEntity::LEVEL_INSTITUTION => 'Institution'];

        $companies = StateCorporation::query()->with('ministry.parent')->orderBy('name')->get()
            ->map(fn (StateCorporation $c) => ['client' => $c, 'holder' => $c->effectiveAssignedRmId(), 'key' => 'sc-'.$c->id, 'kind' => 'Client company']);
        $bodies = GovernmentEntity::query()->orderBy('name')->get()
            ->map(fn (GovernmentEntity $g) => ['client' => $g, 'holder' => $g->assigned_rm_id, 'key' => 'ge-'.$g->id, 'kind' => $levels[$g->level] ?? 'Government body']);

        return $companies->concat($bodies)
            ->filter(fn (array $a) => $a['holder'] === null || ! $active->has($a['holder']))
            ->map(fn (array $a) => ['key' => $a['key'], 'client' => $a['client'], 'kind' => $a['kind'], 'from' => $a['holder'] ? $users->get($a['holder']) : null])
            ->values();
    }

    /**
     * The RMs who can take accounts: active RMs in an active supervisor's team.
     *
     * @return Collection<int, User>
     */
    public function rms(): Collection
    {
        $supervisors = User::query()->where('role', User::ROLE_SUPERVISOR)->where('is_active', true)->pluck('id');

        return User::assignableRms()->whereIn('supervisor_id', $supervisors)->with('supervisor:id,name')->orderBy('name')->get();
    }

    /**
     * Who gets which account, without moving anything.
     *
     * @return array{moves: list<array{key: string, client: StateCorporation|GovernmentEntity, kind: string, from: ?User, to: User}>, after: Collection<int, array{rm: User, before: int, after: int}>}
     */
    public function plan(int $seed): array
    {
        $rms = $this->rms()->keyBy('id');
        if ($rms->isEmpty()) {
            return ['moves' => [], 'after' => collect()];
        }

        $before = $this->load($rms->keys()->all());
        $load = $before;
        $random = new Randomizer(new Mt19937($seed));
        $accounts = $this->unallocated()->all();
        $accounts = $accounts === [] ? [] : $random->shuffleArray($accounts);
        $moves = [];

        foreach ($accounts as $account) {
            $fewest = min($load);
            $candidates = array_keys(array_filter($load, fn (int $n) => $n === $fewest));
            $rmId = $candidates[$random->getInt(0, count($candidates) - 1)];
            $load[$rmId]++;
            $moves[] = $account + ['to' => $rms[$rmId]];
        }

        usort($moves, fn ($a, $b) => strcasecmp($a['to']->name, $b['to']->name) ?: strcasecmp($a['client']->name, $b['client']->name));

        return [
            'moves' => $moves,
            'after' => $rms->map(fn (User $rm) => ['rm' => $rm, 'before' => $before[$rm->id], 'after' => $load[$rm->id]])->sortBy('rm.name')->values(),
        ];
    }

    /**
     * Makes the plan's moves. An account someone allocated in the meantime is left alone.
     *
     * @return int the accounts allocated
     */
    public function apply(int $seed): int
    {
        return DB::transaction(function () use ($seed) {
            $moves = $this->plan($seed)['moves'];
            $ids = fn (string $prefix) => collect($moves)->filter(fn ($m) => str_starts_with($m['key'], $prefix))->map(fn ($m) => $m['client']->id)->all();
            $companies = StateCorporation::query()->whereKey($ids('sc-'))->lockForUpdate()->get()->keyBy('id');
            $bodies = GovernmentEntity::query()->whereKey($ids('ge-'))->lockForUpdate()->get()->keyBy('id');
            $stillFree = $this->unallocated()->pluck('key')->flip();
            $done = 0;

            foreach ($moves as $m) {
                if (! $stillFree->has($m['key'])) {
                    continue;
                }
                $client = str_starts_with($m['key'], 'sc-') ? $companies[$m['client']->id] : $bodies[$m['client']->id];
                $client->update(['assigned_rm_id' => $m['to']->id]);
                AuditLog::record($client instanceof StateCorporation ? 'client.rm_assigned' : 'government_body.rm_assigned', $client, [
                    'client' => $client->name,
                    'previous_rm' => $m['from']?->name,
                    'new_rm' => $m['to']->name,
                    'reason' => 'Random allocation of unallocated accounts',
                ]);
                $done++;
            }

            AuditLog::record('accounts.randomly_allocated', null, ['accounts' => $done, 'seed' => $seed]);

            return $done;
        });
    }

    /**
     * The accounts each RM holds now: client companies (direct or through their state department) and government
     * bodies.
     *
     * @param  list<int>  $rmIds
     * @return array<int, int>
     */
    private function load(array $rmIds): array
    {
        $companies = StateCorporation::query()->with('ministry.parent')->get()->map->effectiveAssignedRmId()->filter()->countBy();
        $bodies = GovernmentEntity::query()->whereIn('assigned_rm_id', $rmIds)->pluck('assigned_rm_id')->countBy();

        return collect($rmIds)->mapWithKeys(fn (int $id) => [$id => (int) ($companies[$id] ?? 0) + (int) ($bodies[$id] ?? 0)])->all();
    }
}
