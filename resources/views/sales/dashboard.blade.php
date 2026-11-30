@use('App\Models\SalesRequest')
@use('App\Support\SalesPipeline')
<x-layout title="Sales dashboard">
    @php
        $kes = fn (int $m) => $m >= 100_000_000 ? 'KES '.number_format($m / 100 / 1_000_000, 2).'M' : 'KES '.number_format($m / 100);
        $link = fn (array $change) => route('sales.dashboard', array_filter(array_merge($filters, $change), fn ($v) => $v !== null && $v !== ''));
        $h = $headline;
        $presets = ['This month' => [today()->startOfMonth()->toDateString(), today()->toDateString()], 'Last month' => [today()->subMonthNoOverflow()->startOfMonth()->toDateString(), today()->subMonthNoOverflow()->endOfMonth()->toDateString()], 'Last 7 days' => [today()->subDays(6)->toDateString(), today()->toDateString()], 'This year' => [today()->startOfYear()->toDateString(), today()->toDateString()]];
    @endphp

    <x-page-header title="Sales dashboard" :subtitle="'Pipeline and reporting from '.\Illuminate\Support\Carbon::parse($filters['from'])->format('j M Y').' to '.\Illuminate\Support\Carbon::parse($filters['to'])->format('j M Y').'. Stages are owned by each opportunity, not read from reports.'">
        <x-slot:actions><a href="{{ route('lso-execution.index') }}" class="btn btn-secondary">Execution dashboard</a></x-slot:actions>
    </x-page-header>

    <div class="mb-6 bg-panel border border-border rounded-xl p-4 shadow-sm flex flex-col gap-4">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Period">
            @foreach ($presets as $label => [$f, $t])
                <a href="{{ $link(['from' => $f, 'to' => $t]) }}" @class(['rounded-full border px-3 py-1.5 text-sm font-medium', 'border-brand-600 bg-brand-50 text-brand-800' => $filters['from'] === $f && $filters['to'] === $t, 'border-border text-ink' => ! ($filters['from'] === $f && $filters['to'] === $t)])>{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" action="{{ route('sales.dashboard') }}" class="flex flex-wrap gap-3 items-end">
            <div><label for="from" class="field-label">From</label><input type="date" id="from" name="from" value="{{ $filters['from'] }}" class="field-control"></div>
            <div><label for="to" class="field-label">To</label><input type="date" id="to" name="to" value="{{ $filters['to'] }}" class="field-control"></div>
            <div><label for="lot" class="field-label">Lot</label><select id="lot" name="lot" class="field-control"><option value="">All</option>@foreach (SalesPipeline::LOTS as $v => $t)<option value="{{ $v }}" @selected($filters['lot'] === $v)>{{ $t }}</option>@endforeach</select></div>
            <div><label for="stage" class="field-label">Stage</label><select id="stage" name="stage" class="field-control"><option value="">All</option>@foreach (SalesPipeline::STAGES as $v => $t)<option value="{{ $v }}" @selected($filters['stage'] === $v)>{{ $t }}</option>@endforeach</select></div>
            <div><label for="supervisor_id" class="field-label">Supervisor</label><select id="supervisor_id" name="supervisor_id" class="field-control"><option value="">All</option>@foreach ($supervisorList as $s)<option value="{{ $s->id }}" @selected($filters['supervisor_id'] === $s->id)>{{ $s->name }}</option>@endforeach</select></div>
            <div><label for="rm_id" class="field-label">RM</label><select id="rm_id" name="rm_id" class="field-control"><option value="">All</option>@foreach ($rmList as $r)<option value="{{ $r->id }}" @selected($filters['rm_id'] === $r->id)>{{ $r->name }}</option>@endforeach</select></div>
            <button class="btn btn-primary">Filter</button>
            <a href="{{ route('sales.dashboard') }}" class="btn btn-secondary">Clear</a>
        </form>
    </div>

    <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-4 mb-6">
        <x-stat-tile label="Open opportunities" icon="layout-dashboard" tone="green" :value="number_format($h['open'])" :hint="$kes($h['value']).' estimated'" />
        <x-stat-tile label="Won in period" icon="circle-check" tone="teal" :value="number_format($h['won'])" hint="Job orders approved" />
        <x-stat-tile label="Stale" icon="clock" tone="rose" :value="number_format($h['stale'])" :hint="'No activity in '.SalesPipeline::STALE_DAYS.'+ days; '.$h['no_activity_30'].' in 30+'" />
        <x-stat-tile label="Overdue actions" icon="alert-triangle" tone="rose" :value="number_format($h['overdue'])" />
        <x-stat-tile label="Reports" icon="file-text" tone="violet" :value="number_format($h['reports'])" :hint="'of '.number_format($h['reports_expected']).' expected ('.$workingDays.' working days). Quality '.($h['quality'] ?? '—').'%'" />
        <x-stat-tile label="Needs attention" icon="alert-circle" tone="gold" :value="number_format($h['orphans'] + $h['unclassified'])" :hint="$h['orphans'].' need an RM, '.$h['unclassified'].' lot to classify, '.$h['go_no_go'].' Go/No-Go'" />
    </div>

    <x-business-flow :flow="$flow" />

    {{-- Pipeline by lot and stage --}}
    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm overflow-x-auto">
        <h2 class="font-medium text-ink">Pipeline by lot and stage <span class="text-sm font-normal text-ink-faint">· open opportunities, estimated value</span></h2>
        <table class="mt-3 w-full text-sm">
            <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Lot</th>@foreach (SalesPipeline::STAGES as $stage => $label)<th class="py-1 font-medium text-right">{{ $loop->iteration }} · {{ $label }}</th>@endforeach</tr></thead>
            <tbody class="divide-y divide-border">
                @foreach ($pipeline as $lot => $stages)
                    <tr>
                        <td class="py-2 whitespace-nowrap">{{ SalesPipeline::LOTS[$lot] }}</td>
                        @foreach ($stages as $stage => $cell)
                            <td class="py-2 text-right tabular-nums"><a href="{{ route('pipeline.index', ['lot' => $lot, 'stage' => $stage, 'view' => 'list']) }}" class="font-medium text-brand-700 hover:underline">{{ $cell['count'] }}</a>@if ($cell['value'])<span class="block text-xs text-ink-faint">{{ $kes($cell['value']) }}</span>@endif</td>
                        @endforeach
                    </tr>
                @endforeach
                <tr class="text-ink-muted">
                    <td class="py-2">Conversion to the next stage</td>
                    @foreach ($conversion as $stage => $c)<td class="py-2 text-right tabular-nums">{{ $c['next'] === null ? '—' : $c['next'].'%' }}<span class="block text-xs text-ink-faint">{{ $c['reached'] }} reached</span></td>@endforeach
                </tr>
                <tr class="text-ink-muted">
                    <td class="py-2">Average days in stage</td>
                    @foreach ($daysInStage as $days)<td class="py-2 text-right tabular-nums">{{ $days ?? '—' }}</td>@endforeach
                </tr>
            </tbody>
        </table>
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Waiting on</h2>
            <ul class="mt-3 flex flex-col gap-1 text-sm">@foreach ($waiting as $status => $count)<li class="flex justify-between"><span>{{ SalesPipeline::STATUSES[$status] }}</span><span class="tabular-nums">{{ $count }}</span></li>@endforeach</ul>
        </section>
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Outcomes (all time)</h2>
            <ul class="mt-3 flex flex-col gap-1 text-sm">@foreach ($outcomes as $outcome => $count)<li class="flex justify-between"><span>{{ SalesPipeline::OUTCOMES[$outcome] }}</span><span class="tabular-nums">{{ $count }}</span></li>@endforeach</ul>
        </section>
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Approvals in period</h2>
            <ul class="mt-3 flex flex-col gap-1 text-sm">
                @foreach ($requests['by_type'] as $type => $statuses)
                    <li class="flex justify-between gap-2"><span>{{ SalesRequest::TYPES[$type] }}</span><span class="tabular-nums text-right">{{ $statuses->sum() }} · {{ $statuses['approved'] }} approved · {{ $statuses['returned'] }} returned · {{ $statuses['rejected'] }} rejected</span></li>
                @endforeach
                <li class="flex justify-between"><span>Waiting now</span><a href="{{ route('approvals.index') }}" class="tabular-nums text-brand-700 hover:underline">{{ $requests['pending'] }}</a></li>
                <li class="flex justify-between"><span>Average turnaround</span><span class="tabular-nums">{{ $requests['turnaround_hours'] === null ? '—' : $requests['turnaround_hours'].' h' }}</span></li>
                @foreach ($requests['closings_by_reason'] as $reason => $count)<li class="flex justify-between text-ink-muted"><span>Closed: {{ $reason }}</span><span class="tabular-nums">{{ $count }}</span></li>@endforeach
            </ul>
        </section>
    </div>

    @if ($supervisors->isNotEmpty() && ! $filters['rm_id'])
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm overflow-x-auto">
            <h2 class="font-medium text-ink">By supervisor <span class="text-sm font-normal text-ink-faint">· every supervisor reports to {{ \App\Models\User::headOfSales()?->name ?? 'the Head of Sales (not set yet)' }}</span></h2>
            <table class="mt-3 w-full text-sm">
                <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Supervisor</th><th class="py-1 font-medium text-right">RMs</th><th class="py-1 font-medium text-right">Open</th><th class="py-1 font-medium text-right">Stale</th><th class="py-1 font-medium text-right">Reports / expected</th><th class="py-1 font-medium text-right">Quality</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($supervisors as $s)
                        <tr><td class="py-2"><a href="{{ $link(['supervisor_id' => $s['supervisor']->id, 'rm_id' => null]) }}" class="text-brand-700 hover:underline">{{ $s['supervisor']->name }}</a></td><td class="py-2 text-right tabular-nums">{{ $s['rms'] }}</td><td class="py-2 text-right tabular-nums">{{ $s['open'] }}</td><td class="py-2 text-right tabular-nums">{{ $s['stale'] }}</td><td class="py-2 text-right tabular-nums">{{ $s['reports'] }} / {{ $s['expected'] }}</td><td class="py-2 text-right tabular-nums">{{ $s['quality'] === null ? '—' : $s['quality'].'%' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm overflow-x-auto">
        <h2 class="font-medium text-ink">By RM</h2>
        <table class="mt-3 w-full text-sm">
            <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">RM</th><th class="py-1 font-medium text-right">Open</th><th class="py-1 font-medium text-right">Pipeline value</th><th class="py-1 font-medium text-right">Stale</th><th class="py-1 font-medium text-right">Reports / expected</th><th class="py-1 font-medium text-right">Quality</th><th class="py-1 font-medium text-right">LSOs vs target</th></tr></thead>
            <tbody class="divide-y divide-border">
                @forelse ($rms as $r)
                    <tr>
                        <td class="py-2"><a href="{{ $link(['rm_id' => $r['rm']->id]) }}" class="text-brand-700 hover:underline">{{ $r['rm']->name }}</a></td>
                        <td class="py-2 text-right tabular-nums">{{ $r['open'] }}</td>
                        <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $r['value'] ? $kes($r['value']) : '—' }}</td>
                        <td class="py-2 text-right tabular-nums">{{ $r['stale'] }}</td>
                        <td class="py-2 text-right tabular-nums">{{ $r['reports'] }} / {{ $r['expected'] }}</td>
                        <td class="py-2 text-right tabular-nums">{{ $r['quality'] === null ? '—' : $r['quality'].'%' }}</td>
                        <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $r['actual_count'] }}{{ $r['target_count'] ? ' / '.$r['target_count'] : '' }}@if ($r['target_value'])<span class="block text-xs text-ink-faint">{{ $kes($r['actual_value']) }} / {{ $kes($r['target_value']) }}</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-2 text-ink-muted">No active RMs in scope.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    @if ($accounts->isNotEmpty())
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm overflow-x-auto">
            <h2 class="font-medium text-ink">Accounts <span class="text-sm font-normal text-ink-faint">· least recent activity first</span></h2>
            <table class="mt-3 w-full text-sm">
                <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Client</th><th class="py-1 font-medium">Lot</th><th class="py-1 font-medium">Stage</th><th class="py-1 font-medium">Status</th><th class="py-1 font-medium">Last activity</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($accounts as $o)
                        <tr><td class="py-2"><a href="{{ route('pipeline.show', $o) }}" class="text-brand-700 hover:underline">{{ $o->client()?->name }}</a></td><td class="py-2">{{ $o->lot ?: 'To confirm' }}</td><td class="py-2">{{ $o->stageLabel() }}</td><td class="py-2">{{ SalesPipeline::STATUSES[$o->status] }}</td><td class="py-2 tabular-nums">{{ $o->last_activity_at?->format('d M Y') ?? '—' }}@if ($o->isStale())<span class="text-xs text-red-700"> · stale</span>@endif</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endif

    <p class="text-sm text-ink-faint">Expected reports: {{ \App\Services\SalesDashboard::REPORTS_PER_RM_PER_DAY }} per active RM per working day. Quality: the share of a report's structured fields filled (activity outcome, contact, a dated next action, a summary of 20+ characters). Conversion: of the opportunities that reached a stage, the share that reached the next one.</p>
</x-layout>
