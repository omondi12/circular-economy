<x-layout title="Allocate at Random">
    @php
        $max = \App\Services\RmAllocation::MAX_ACCOUNTS;
        $moves = collect($plan['moves']);
        $over = $plan['after']->where('after', '>', $max)->count();
    @endphp

    <x-page-header
        title="Allocate unallocated accounts at random"
        subtitle="Nothing has moved yet. Every client company and government body with no RM, or held by a deactivated user, is dealt at random to the active RMs in a supervisor team, each to the RM with the fewest accounts at that moment. Check the list, draw again if you want a different spread, then apply."
        :back="route('admin.allocation.index')"
        back-label="Back to areas & rules"
    />

    @if ($rmCount === 0)
        <x-empty-state title="No RM can take accounts." message="Put active RMs in a supervisor team on the Supervisors tab first." />
    @elseif ($moves->isEmpty())
        <x-empty-state title="Every account has a working RM." message="There is nothing to allocate." />
    @else
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
            <x-stat-tile label="Accounts to allocate" icon="inbox" tone="violet" :value="number_format($moves->count())" :hint="$moves->countBy('kind')->map(fn ($n, $k) => $k.' '.$n)->join(' · ')" />
            <x-stat-tile label="RMs receiving" icon="users" tone="teal" :value="number_format($moves->pluck('to.id')->unique()->count())" :hint="'Of '.$rmCount.' active RMs in a supervisor team'" />
            <x-stat-tile label="Held by deactivated users" icon="alert-triangle" tone="gold" :value="number_format($moves->whereNotNull('from')->count())" hint="Move to an active RM" />
            <x-stat-tile label="RMs above {{ $max }} after" icon="building" tone="rose" :value="number_format($over)" :hint="$over ? 'There are more accounts than RMs can take at '.$max.' each' : 'Every RM stays within the rule'" />
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
            <section class="lg:col-span-2 bg-panel border border-border rounded-xl overflow-hidden shadow-sm">
                <h2 class="px-5 pt-5 font-medium text-ink">{{ $moves->count() }} {{ $moves->count() === 1 ? 'account' : 'accounts' }}</h2>
                <div class="mt-3 border-t border-border overflow-x-auto">
                    <table data-stack class="w-full text-sm">
                        <thead class="bg-brand-50 text-left text-ink-faint">
                            <tr>
                                <th class="px-4 py-2 font-medium">Account</th>
                                <th class="px-4 py-2 font-medium">Type</th>
                                <th class="px-4 py-2 font-medium">Now</th>
                                <th class="px-4 py-2 font-medium">To</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($moves as $m)
                                <tr>
                                    <td class="px-4 py-2 font-medium" data-label="Account">{{ $m['client']->name }}</td>
                                    <td class="px-4 py-2 text-xs text-ink-faint" data-label="Type">{{ $m['kind'] }}</td>
                                    <td class="px-4 py-2 text-ink-muted" data-label="Now">{{ $m['from'] ? $m['from']->name.' (deactivated)' : 'No RM' }}</td>
                                    <td class="px-4 py-2" data-label="To">{{ $m['to']->name }}<span class="block text-xs text-ink-faint">{{ $m['to']->supervisor?->name ? 'Team of '.$m['to']->supervisor->name : '' }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">Each RM after</h2>
                <ul class="mt-3 divide-y divide-border text-sm">
                    @foreach ($plan['after'] as $r)
                        <li class="flex justify-between gap-3 py-2">
                            <span>{{ $r['rm']->name }}<span class="block text-xs text-ink-faint">{{ $r['rm']->supervisor?->name }}</span></span>
                            <span class="whitespace-nowrap tabular-nums {{ $r['after'] > $max ? 'text-danger' : '' }}">{{ $r['before'] }} → {{ $r['after'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>

        <form method="POST" action="{{ route('admin.allocation.random.apply') }}" class="flex flex-wrap justify-end gap-3"
            onsubmit="return confirm('Allocate {{ $moves->count() }} account(s) as listed? Each one is recorded in the audit log.')">
            @csrf
            <input type="hidden" name="seed" value="{{ $seed }}">
            <a href="{{ route('admin.allocation.index') }}" class="btn btn-secondary">Cancel</a>
            <a href="{{ route('admin.allocation.random') }}" class="btn btn-secondary">Draw again</a>
            <button type="submit" class="btn btn-primary">Allocate these accounts</button>
        </form>
    @endif
</x-layout>
