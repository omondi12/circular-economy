<x-layout title="Rules">
    @php
        $max = \App\Services\RmAllocation::MAX_ACCOUNTS;
        $breaks = $check['over']->count() + $check['unassigned']->count();
    @endphp

    <x-page-header
        title="Assign RMs"
        :subtitle="'The boss\'s rule: no RM has more than '.$max.' accounts (a County Government counts the same as a parastatal).'"
        :back="route('admin.dashboard')"
        back-label="Back to admin"
    />

    <div class="inline-flex flex-wrap rounded-lg border border-border bg-white p-1 text-sm mb-6">
        @foreach (['ministries' => 'Ministries', 'state-departments' => 'State Departments', 'institutions' => 'Institutions', 'clients' => 'Clients', 'allocation' => 'Rules'] as $key => $label)
            <a href="{{ $key === 'allocation' ? route('admin.allocation.index') : route('admin.assign-rms', ['view' => $key]) }}"
                @class(['px-3 py-1.5 rounded-md font-medium transition-colors whitespace-nowrap', 'bg-brand-700 text-white' => $key === 'allocation', 'text-ink-faint hover:text-ink' => $key !== 'allocation'])>{{ $label }}</a>
        @endforeach
    </div>

    @if (session('status'))
        <div class="mb-6 rounded-lg border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800" role="status">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="mb-6 rounded-lg border border-danger bg-danger-bg px-4 py-3 text-sm text-danger" role="alert">
            @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    {{-- 1. Rules check --}}
    <h2 class="section-title">Rules check</h2>
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-4">
        <x-stat-tile label="RMs over {{ $max }} accounts" icon="alert-triangle" tone="rose" :value="number_format($check['over']->count())" :hint="'Of '.$check['rms']->count().' active RMs'" />
        <x-stat-tile label="RMs with no accounts" icon="building" tone="gold" :value="number_format($check['empty']->count())" :hint="'Of '.$check['rms']->count().' active RMs'" />
        <x-stat-tile label="Counties held by an RM" icon="building-community" tone="teal" :value="number_format($holders->only($counties->pluck('id')->all())->filter()->count())" :hint="'Of '.$counties->count().' counties'" />
        <x-stat-tile label="Clients nobody covers" icon="inbox" tone="violet" :value="number_format($check['unassigned']->count())" hint="No RM directly or through their state department" />
    </div>
    @if ($unallocated->sum() > 0)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-brand-200 bg-brand-50 px-4 py-3 text-sm text-brand-800">
            <span><strong>{{ number_format($unallocated->sum()) }} accounts have no working RM</strong>, government bodies included: {{ $unallocated->map(fn ($n, $k) => $k.' '.number_format($n))->join(' · ') }}.</span>
            <a href="{{ route('admin.allocation.random') }}" class="btn btn-primary">Allocate them at random</a>
        </div>
    @endif
    @if ($breaks === 0)
        <p class="mb-8 rounded-lg bg-success-bg px-4 py-3 text-sm text-success">Every rule is met.</p>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-8">
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h3 class="font-medium text-ink">RMs over {{ $max }} accounts</h3>
            <p class="mt-1 text-xs text-ink-faint">Move clients to RMs with room on the Clients tab.</p>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($check['over'] as $r)
                    <li class="flex justify-between gap-3 py-2">
                        <span>{{ $r['rm']->name }}</span>
                        <span class="whitespace-nowrap tabular-nums text-danger">{{ $r['accounts'] }} accounts{{ $r['counties'] ? ' · '.$r['counties'].' counties' : '' }}</span>
                    </li>
                @empty
                    <li class="py-2 text-ink-faint">None.</li>
                @endforelse
            </ul>
        </section>
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h3 class="font-medium text-ink">Still to sort out</h3>
            <dl class="mt-3 flex flex-col gap-3 text-sm">
                <div><dt class="text-ink-faint">RMs with no accounts ({{ $check['empty']->count() }})</dt><dd>{{ $check['empty']->map(fn ($r) => $r['rm']->name)->implode(', ') ?: 'None' }}</dd></div>
                <div><dt class="text-ink-faint">Clients nobody covers ({{ $check['unassigned']->count() }})</dt><dd>{{ $check['unassigned']->implode(', ') ?: 'None' }}</dd></div>
            </dl>
        </section>
    </div>

    {{-- 2. Counties and who holds them --}}
    <h2 class="section-title">Counties</h2>
    <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto mb-8">
        <table data-stack class="w-full text-sm">
            <thead class="bg-brand-50 text-left text-ink-faint">
                <tr>
                    <th class="px-4 py-2 font-medium">County</th>
                    <th class="px-4 py-2 font-medium">Held by RM</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @foreach ($counties as $county)
                    <tr>
                        <td class="px-4 py-2 font-medium" data-label="County">{{ \Illuminate\Support\Str::after($county->name, 'County Government of ') }}</td>
                        <td class="px-4 py-2 text-ink-muted" data-label="Held by RM">{{ ($holders[$county->id] ?? null)?->name ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-layout>
