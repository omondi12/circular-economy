<x-layout title="Execution dashboard">
    @php
        $kes = fn (int $m) => $m >= 100_000_000 ? 'KES '.number_format($m / 100 / 1_000_000, 2).'M' : 'KES '.number_format($m / 100);
        $full = fn (int $m) => 'KES '.number_format($m / 100);
        $pct = fn (?float $p) => $p === null ? '—' : rtrim(rtrim(number_format($p, 1), '0'), '.').'%';
        $link = fn (array $change) => route('lso-execution.index', array_filter(array_merge($filters, $change), fn ($v) => $v !== null && $v !== ''));
        $filtered = collect($filters)->filter()->isNotEmpty();
        $stale = \App\Http\Controllers\LsoExecutionController::STALE_DAYS;
        $tone = fn (string $status) => match ($status) {
            'confirmed', 'fully_paid' => 'bg-brand-100 text-brand-800',
            'partly_confirmed', 'active' => 'bg-gold-100 text-gold-700',
            'rejected', 'cancelled' => 'bg-red-50 text-red-700',
            default => 'bg-panel-muted text-ink-muted',
        };
        $monthStart = today()->startOfMonth()->toDateString();
        $lastStart = today()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $lastEnd = today()->subMonthNoOverflow()->endOfMonth()->toDateString();
        $yearStart = today()->startOfYear()->toDateString();
        $presets = [
            'All orders' => ['from' => null, 'to' => null],
            'This month' => ['from' => $monthStart, 'to' => null],
            'Last month' => ['from' => $lastStart, 'to' => $lastEnd],
            'This year' => ['from' => $yearStart, 'to' => null],
        ];
    @endphp

    <x-page-header
        title="Execution dashboard"
        :subtitle="'Has the work been physically delivered? '.number_format($totals['count']).' job order(s)'.($filters['from'] || $filters['to'] ? ' from '.($filters['from'] ? \Illuminate\Support\Carbon::parse($filters['from'])->format('j M Y') : 'the start').' to '.($filters['to'] ? \Illuminate\Support\Carbon::parse($filters['to'])->format('j M Y') : 'today') : '').'. Money is in the Finance panel below.'"
        :back="route('dashboard')"
        back-label="Back to dashboard"
    />

    {{-- Period and filters --}}
    <div class="mb-6 bg-panel border border-border rounded-xl p-4 shadow-sm flex flex-col gap-4">
        <div class="flex flex-wrap gap-2" role="group" aria-label="Period">
            @foreach ($presets as $label => $range)
                @php $on = $filters['from'] === ($range['from'] ?? '') && $filters['to'] === ($range['to'] ?? ''); @endphp
                <a href="{{ $link($range) }}" aria-current="{{ $on ? 'true' : 'false' }}" @class(['rounded-full border px-3 py-1.5 text-sm font-medium transition-colors', 'border-brand-500 bg-brand-50 text-brand-800' => $on, 'border-border text-ink hover:border-brand-300' => ! $on])>{{ $label }}</a>
            @endforeach
        </div>
        <form method="GET" action="{{ route('lso-execution.index') }}" class="flex flex-wrap gap-3 items-end">
            <div><label for="from" class="field-label">From</label><input type="date" id="from" name="from" value="{{ $filters['from'] }}" max="{{ today()->toDateString() }}" class="field-control"></div>
            <div><label for="to" class="field-label">To</label><input type="date" id="to" name="to" value="{{ $filters['to'] }}" max="{{ today()->toDateString() }}" class="field-control"></div>
            <div><label for="manager_id" class="field-label">Execution Manager</label><select id="manager_id" name="manager_id" class="field-control"><option value="">All</option>@foreach ($managers as $id => $name)<option value="{{ $id }}" @selected($filters['manager_id'] === (string) $id)>{{ $name }}</option>@endforeach</select></div>
            <div><label for="kind" class="field-label">Order type</label><select id="kind" name="kind" class="field-control"><option value="">All</option><option value="sale" @selected($filters['kind'] === 'sale')>Sale LSOs (Lot 1)</option><option value="disposal" @selected($filters['kind'] === 'disposal')>Disposal service orders (Lot 2)</option></select></div>
            <button class="btn btn-primary">Filter</button>
            @if ($filtered)<a href="{{ route('lso-execution.index') }}" class="btn btn-secondary">Clear</a>@endif
        </form>
    </div>

    @if ($approvals)
        <x-job-order-approvals :summary="$approvals" />
    @endif

    <x-business-flow :flow="$flow" title="From qualified business to execution" :qualified="false" />

    {{-- Operations --}}
    <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-4 mb-6">
        <x-stat-tile label="Job orders" icon="document" tone="violet" :value="number_format($totals['count'])" :hint="$totals['new'].' new, '.$totals['unassigned'].' waiting for the Head of Operations'" />
        <x-stat-tile label="In progress" icon="refresh" tone="green" :value="number_format($totals['in_progress'])" :hint="$totals['on_hold'].' on hold'" />
        <x-stat-tile label="Completed" icon="circle-check" tone="teal" :value="number_format($totals['completed'])" :hint="'Handed to Finance. '.$totals['closed'].' cancelled or returned'" />
        <x-stat-tile label="Stalled" icon="alert-triangle" tone="rose" :value="number_format($totals['stalled'])" :hint="'No stage movement in '.\App\Support\ExecutionPipeline::STALE_DAYS.'+ days'" />
        <x-stat-tile label="Collections" icon="recycle" tone="gold" :value="number_format($totals['collections'])" :hint="$totals['planned_collections'] ? 'of '.number_format($totals['planned_collections']).' planned' : 'Recorded on job orders'" />
        <x-stat-tile label="SLA breaches" icon="clock" tone="rose" :value="number_format($totals['sla_breaches'])" :hint="$totals['doc_backlog'].' waiting for a stage document'" />
    </div>
    <p class="mb-6 text-sm text-ink-muted">Average time to assign: {{ $totals['days_to_assign'] === null ? '—' : $totals['days_to_assign'].' day(s)' }} · average time in the current stage: {{ $totals['days_in_stage'] === null ? '—' : $totals['days_in_stage'].' day(s)' }}. <a href="{{ route('execution.index') }}" class="text-brand-700 hover:underline">Open the job order queue</a></p>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        @foreach ($byStage as $lotNumber => $stages)
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">{{ \App\Support\SalesPipeline::LOTS[$lotNumber] }}: job orders by stage</h2>
                <ol class="mt-3 flex flex-col gap-2 text-sm">
                    @foreach ($stages as $key => $stage)
                        <li class="flex items-center justify-between gap-3"><span>{{ $loop->iteration }} · {{ $stage['label'] }}</span><span class="tabular-nums font-medium">{{ $stage['count'] }}</span></li>
                    @endforeach
                </ol>
            </section>
        @endforeach
    </div>

    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm overflow-x-auto">
        <h2 class="font-medium text-ink">By Execution Manager</h2>
        <table class="mt-3 w-full text-sm">
            <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Execution Manager</th><th class="py-1 font-medium text-right">Open</th><th class="py-1 font-medium text-right">Stalled</th><th class="py-1 font-medium text-right">Completed</th><th class="py-1 font-medium text-right">Days in stage</th></tr></thead>
            <tbody class="divide-y divide-border">
                @forelse ($byManager as $m)
                    <tr><td class="py-2">@if ($m['manager'])<a href="{{ $link(['manager_id' => (string) $m['manager']->id]) }}" class="text-brand-700 hover:underline">{{ $m['manager']->name }}</a>@else<span class="text-ink-muted">Unassigned</span>@endif</td><td class="py-2 text-right tabular-nums">{{ $m['open'] }}</td><td class="py-2 text-right tabular-nums">{{ $m['stalled'] }}</td><td class="py-2 text-right tabular-nums">{{ $m['completed'] }}</td><td class="py-2 text-right tabular-nums">{{ $m['days_in_stage'] ?? '—' }}</td></tr>
                @empty
                    <tr><td colspan="5" class="py-2 text-ink-muted">No job orders yet. They arrive when the Head of Sales approves a Job Order Form.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    @if ($jobOrders->isNotEmpty())
        <h2 class="mb-3 font-medium text-ink">Job orders <span class="text-sm font-normal text-ink-faint">· stalled first</span></h2>
        <div class="mb-8 bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint"><tr><th class="px-4 py-2 font-medium">Job order</th><th class="px-4 py-2 font-medium">Client</th><th class="px-4 py-2 font-medium">Stage</th><th class="px-4 py-2 font-medium">Progress</th><th class="px-4 py-2 font-medium">Collections</th><th class="px-4 py-2 font-medium">Execution Manager</th><th class="px-4 py-2 font-medium">RM / supervisor</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($jobOrders as $jo)
                        @php $p = $jo->progress(); @endphp
                        <tr class="align-top">
                            <td class="px-4 py-3 whitespace-nowrap"><a href="{{ route('execution.show', $jo) }}" class="font-medium text-brand-700 hover:underline">{{ $jo->number }}</a><span class="block text-xs text-ink-faint">Lot {{ $jo->lot }}</span></td>
                            <td class="px-4 py-3">{{ $jo->client()?->name }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $jo->stageLabel() }}<span class="block text-xs text-ink-faint">{{ $jo->statusLabel() }} · {{ $jo->daysInStage() }}d</span>@if ($jo->isStalled())<span class="block text-xs font-medium text-red-700">Stalled</span>@endif</td>
                            <td class="px-4 py-3"><span class="tabular-nums">{{ $p['done'] }}/{{ $p['total'] }} stages</span><span class="mt-1 block h-1.5 w-24 overflow-hidden rounded-full bg-panel-muted" aria-hidden="true"><span class="block h-full rounded-full bg-brand-700" style="width: {{ $p['pct'] }}%"></span></span></td>
                            <td class="px-4 py-3 tabular-nums">{{ $jo->collections_count }}{{ $jo->planned_collections ? ' of '.$jo->planned_collections : '' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $jo->executionManager?->name ?? 'Unassigned' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-ink-muted">{{ $jo->rm?->name ?? '—' }}<span class="block text-xs text-ink-faint">{{ $jo->rm?->supervisor?->name }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Finance (read only) --}}
    <section class="mb-6 rounded-xl border border-border bg-gold-50 p-5" aria-labelledby="finance">
        <h2 id="finance" class="font-medium text-ink">Finance <span class="text-sm font-normal text-ink-muted">· read only, from payments and revenue Finance confirmed. Not a measure of execution.</span></h2>
        <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <x-stat-tile label="Order value" icon="scale" tone="green" :value="$kes($total['value'])" :hint="number_format($total['count']).' order(s)'.($total['cancelled'] ? ', '.$total['cancelled'].' cancelled not counted' : '')" />
            <x-stat-tile label="Collected" icon="calendar" tone="teal" :value="$kes($total['received'])" :hint="$pct($total['pct']).' of the value. Westport earned '.$kes($total['earned'])" />
            <x-stat-tile label="Balance" icon="building" tone="gold" :value="$kes($total['balance'])" :hint="$total['executed'].' order(s) fully paid'" />
            <x-stat-tile label="Payment stalled" icon="alert-triangle" tone="rose" :value="number_format($total['stale'])" :hint="'Issued '.$stale.'+ days ago, nothing paid'" />
        </div>

        @if ($orders->isEmpty())
            <x-empty-state :title="$filtered ? 'No orders match these filters.' : 'No orders yet.'" />
        @else
            <div class="mt-4 bg-panel border border-border rounded-xl overflow-hidden overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint">
                        <tr><th class="px-4 py-2 font-medium">Order</th><th class="px-4 py-2 font-medium">Customer</th><th class="px-4 py-2 font-medium">Issued</th><th class="px-4 py-2 font-medium">Payment status</th><th class="px-4 py-2 font-medium text-right">Value</th><th class="px-4 py-2 font-medium text-right">Collected</th><th class="px-4 py-2 font-medium text-right">Balance</th><th class="px-4 py-2 font-medium">Paid</th><th class="px-4 py-2 font-medium">RM / supervisor</th></tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($orders as $o)
                            <tr @class(['align-top', 'text-ink-muted' => $o['cancelled']])>
                                <td class="px-4 py-3 whitespace-nowrap"><span class="font-medium">{{ $o['reference'] }}</span><span class="block text-xs text-ink-faint">{{ $o['kind'] === 'sale' ? 'Sale LSO (Lot 1)' : 'Disposal (Lot 2)' }}</span></td>
                                <td class="px-4 py-3 max-w-xs"><span class="line-clamp-2">{{ $o['customer'] }}</span></td>
                                <td class="px-4 py-3 whitespace-nowrap tabular-nums">{{ $o['date']?->format('d M Y') ?? '—' }}@if ($o['days'] !== null)<span class="block text-xs text-ink-faint">{{ $o['days'] }} {{ $o['days'] === 1 ? 'day' : 'days' }} ago</span>@endif</td>
                                <td class="px-4 py-3 whitespace-nowrap"><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $tone($o['status']) }}">{{ \App\Services\OrderBook::statusLabel($o['status']) }}</span>@if ($o['stale'])<span class="mt-1 flex items-center gap-1 text-xs font-medium text-red-700"><x-icon name="alert-circle" :size="14" />Payment stalled</span>@endif</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $full($o['value']) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $full($o['received']) }}<span class="block text-xs text-ink-faint">{{ $o['items'] }} {{ $o['kind'] === 'sale' ? ($o['items'] === 1 ? 'payment' : 'payments') : ($o['items'] === 1 ? 'collection' : 'collections') }}</span></td>
                                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $full($o['balance']) }}</td>
                                <td class="px-4 py-3 tabular-nums">{{ $pct($o['pct']) }}</td>
                                <td class="px-4 py-3 whitespace-nowrap text-ink-muted">{{ $o['rm']?->name ?? '—' }}<span class="block text-xs text-ink-faint">{{ $o['supervisor']?->name ?? 'No supervisor' }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <p class="mt-6 flex items-start gap-2 text-sm text-ink-faint">
        <x-icon name="info" :size="16" />
        <span>Execution progress counts stages done and collections recorded, whatever has been paid: a Lot 2 order with five collections shows five collections even before Finance confirms the revenue. Stalled: no stage movement in {{ \App\Support\ExecutionPipeline::STALE_DAYS }} days. In the Finance panel, "Paid" is the share of an order's value collected in payments Finance confirmed, and a Lot 1 LSO is KES 0 until the auction sets its value. The sales pipeline is on the <a href="{{ route('sales.dashboard') }}" class="text-brand-700 hover:underline">sales dashboard</a>.</span>
    </p>
</x-layout>
