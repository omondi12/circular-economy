<x-layout title="LSO execution">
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
        title="LSO execution"
        :subtitle="'Where each client stands in the stages of its lot, and how far each order has been executed: the share of its value collected in payments Finance has confirmed. '.number_format($total['count']).' order(s)'.($filters['from'] || $filters['to'] ? ' issued '.($filters['from'] ? 'from '.\Illuminate\Support\Carbon::parse($filters['from'])->format('j M Y').' ' : '').($filters['to'] ? 'to '.\Illuminate\Support\Carbon::parse($filters['to'])->format('j M Y') : 'to today') : '').'.'"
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
            <div><label for="from" class="field-label">Issued from</label><input type="date" id="from" name="from" value="{{ $filters['from'] }}" max="{{ today()->toDateString() }}" class="field-control"></div>
            <div><label for="to" class="field-label">Issued to</label><input type="date" id="to" name="to" value="{{ $filters['to'] }}" max="{{ today()->toDateString() }}" class="field-control"></div>
            <div><label for="supervisor_id" class="field-label">Supervisor</label><select id="supervisor_id" name="supervisor_id" class="field-control"><option value="">All</option>@foreach ($supervisors as $id => $name)<option value="{{ $id }}" @selected($filters['supervisor_id'] === (string) $id)>{{ $name }}</option>@endforeach</select></div>
            <div><label for="kind" class="field-label">Order type</label><select id="kind" name="kind" class="field-control"><option value="">All</option><option value="sale" @selected($filters['kind'] === 'sale')>Sale LSOs (Lot 1)</option><option value="disposal" @selected($filters['kind'] === 'disposal')>Disposal service orders (Lot 2)</option></select></div>
            <button class="btn btn-primary">Filter</button>
            @if ($filtered)<a href="{{ route('lso-execution.index') }}" class="btn btn-secondary">Clear</a>@endif
        </form>
    </div>

    {{-- Totals --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-4 mb-6">
        <x-stat-tile label="Orders" icon="document" tone="violet" :value="number_format($total['count'])" :hint="$total['cancelled'] ? $total['cancelled'].' cancelled or rejected, not counted' : 'Sale LSOs and disposal service orders'" />
        <x-stat-tile label="Order value" icon="scale" tone="green" :value="$kes($total['value'])" hint="Stated on the orders" />
        <x-stat-tile label="Collected" icon="calendar" tone="teal" :value="$kes($total['received'])" :hint="'In payments Finance confirmed. Westport earned '.$kes($total['earned'])" />
        <x-stat-tile label="Balance" icon="building" tone="gold" :value="$kes($total['balance'])" hint="Still to collect" />
        <x-stat-tile label="Executed" icon="stamp" tone="green" :value="$pct($total['pct'])" :hint="$total['executed'].' order(s) fully executed'" />
        <x-stat-tile label="Stalled" icon="alert-triangle" tone="rose" :value="number_format($total['stale'])" :hint="'Issued '.$stale.'+ days ago, nothing collected'" />
    </div>

    {{-- Stage pipeline (2026-11-29): where each reported client stands in its lot's stages --}}
    <section class="mb-6" aria-labelledby="pipeline">
        <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
            <h2 id="pipeline" class="font-medium text-ink">Stage pipeline <span class="text-sm font-normal text-ink-faint">· {{ number_format($pipeline['clients']) }} client(s), each at the stage of its latest report</span></h2>
            <a href="{{ route('reports.index') }}" class="text-sm text-brand-700 hover:underline">All reports</a>
        </div>

        @if ($pipeline['clients'] === 0)
            <x-empty-state title="No client reports match these filters." />
        @endif

        @foreach ($pipeline['lots'] as $lot)
            <div x-data="{ open: null, sub: '' }" class="mb-4 bg-panel border border-border rounded-xl p-5 shadow-sm">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h3 class="font-medium text-ink">{{ $lot['label'] }}</h3>
                    <span class="text-sm tabular-nums text-ink-muted">{{ number_format($lot['count']) }} client(s)</span>
                </div>

                <div @class(['mt-4 grid gap-3', 'grid-cols-2 sm:grid-cols-3 lg:grid-cols-4' => count($lot['stages']) > 1, 'grid-cols-1' => count($lot['stages']) === 1])>
                    @foreach ($lot['stages'] as $stage)
                        @php $share = $lot['count'] > 0 ? round($stage['count'] / $lot['count'] * 100) : 0; @endphp
                        <button type="button"
                            x-on:click="open = open === '{{ $stage['key'] }}' ? null : '{{ $stage['key'] }}'; sub = ''"
                            x-bind:aria-expanded="open === '{{ $stage['key'] }}' ? 'true' : 'false'"
                            x-bind:class="open === '{{ $stage['key'] }}' ? 'border-brand-600 bg-brand-50' : 'border-border'"
                            class="rounded-lg border px-4 py-3 text-left transition-colors cursor-pointer">
                            <span class="block text-xs uppercase tracking-wide text-ink-faint">Stage {{ $stage['number'] }}</span>
                            <span class="block font-medium text-ink">{{ $stage['label'] }}</span>
                            <span class="mt-2 block text-2xl font-semibold tabular-nums text-ink">{{ number_format($stage['count']) }}</span>
                            <span class="block text-xs text-ink-faint">{{ $share }}% of the lot's clients</span>
                            <span class="mt-2 block h-1.5 overflow-hidden rounded-full bg-panel-muted" aria-hidden="true"><span class="block h-full rounded-full bg-brand-700" style="width: {{ $share }}%"></span></span>
                        </button>
                    @endforeach
                </div>

                @foreach ($lot['stages'] as $stage)
                    <div x-show="open === '{{ $stage['key'] }}'" x-cloak class="mt-4 border-t border-border pt-3">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h4 class="font-medium text-ink">Stage {{ $stage['number'] }} · {{ $stage['label'] }}</h4>
                            <a href="{{ route('reports.index', ['stage' => $stage['key']]) }}" class="text-sm text-brand-700 hover:underline">Every report at this stage</a>
                        </div>

                        <div class="mt-3 flex flex-wrap gap-2" role="group" aria-label="Sub-stages">
                            <button type="button" x-on:click="sub = ''" x-bind:class="sub === '' ? 'border-brand-600 bg-brand-50 text-brand-800' : 'border-border text-ink'" class="rounded-full border px-3 py-1 text-xs font-medium cursor-pointer">All · {{ $stage['count'] }}</button>
                            @foreach ($stage['subs'] as $sub)
                                <button type="button" x-on:click="sub = @js($sub['label'])" x-bind:class="sub === @js($sub['label']) ? 'border-brand-600 bg-brand-50 text-brand-800' : 'border-border {{ $sub['count'] ? 'text-ink' : 'text-ink-faint' }}'" class="rounded-full border px-3 py-1 text-xs font-medium cursor-pointer">{{ $sub['label'] }} · {{ $sub['count'] }}</button>
                            @endforeach
                        </div>

                        @if ($stage['count'] === 0)
                            <p class="mt-4 text-sm text-ink-muted">No client is at this stage yet.</p>
                        @else
                            <div class="mt-4 overflow-x-auto">
                                <table data-stack class="w-full text-sm">
                                    <thead class="text-left text-ink-faint">
                                        <tr>
                                            <th class="py-1 px-2 font-medium">Client</th>
                                            <th class="py-1 px-2 font-medium">Sub-stage</th>
                                            <th class="py-1 px-2 font-medium">RM / supervisor</th>
                                            <th class="py-1 px-2 font-medium">Last report</th>
                                            <th class="py-1 px-2 font-medium">Next action</th>
                                            <th class="py-1 font-medium">View</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-border">
                                        @foreach ($stage['clients'] as $c)
                                            <tr class="align-top" x-show="sub === '' || sub === @js($c['sub'])">
                                                <td class="py-2 px-2 max-w-xs">
                                                    @if ($c['client'])<a href="{{ route('state-corporations.show', $c['client']) }}" class="font-medium text-brand-700 hover:underline">{{ $c['client']->name }}</a>@else<span class="text-ink-muted">Client removed</span>@endif
                                                </td>
                                                <td class="py-2 px-2">{{ $c['sub'] }}</td>
                                                <td class="py-2 px-2 whitespace-nowrap">{{ $c['rm']?->name ?? '—' }}<span class="block text-xs text-ink-faint">{{ $c['supervisor']?->name ?? 'No supervisor' }}</span></td>
                                                <td class="py-2 px-2 whitespace-nowrap tabular-nums">
                                                    {{ $c['date']?->format('d M Y') ?? '—' }}
                                                    @if ($c['days'] !== null)<span class="block text-xs text-ink-faint">{{ $c['days'] === 0 ? 'today' : $c['days'].' '.($c['days'] === 1 ? 'day' : 'days').' ago' }}</span>@endif
                                                </td>
                                                <td class="py-2 px-2 max-w-xs">
                                                    <span class="line-clamp-2">{{ $c['next_action'] ?: '—' }}</span>
                                                    @if ($c['follow_up'])<span class="block text-xs text-ink-faint">Follow up {{ $c['follow_up']->format('d M Y') }}</span>@endif
                                                </td>
                                                <td class="py-2 whitespace-nowrap">
                                                    <a href="{{ route('reports.index', array_filter(['q' => $c['client']?->name])) }}" class="text-brand-700 hover:underline">Reports</a>
                                                    @if ($c['document'] && $stage['document'])
                                                        <a href="{{ route('reports.document', $c['report']) }}" class="mt-1 flex items-center gap-1 text-brand-700 hover:underline"><x-icon name="file-text" :size="14" />{{ $stage['document'] }}</a>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </section>

    @if ($orders->isEmpty())
        <x-empty-state :title="$filtered ? 'No orders match these filters.' : 'No orders yet.'" />
    @else
        {{-- Executed so far --}}
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="overall">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 id="overall" class="font-medium text-ink">Executed so far</h2>
                <span class="text-sm tabular-nums text-ink-muted">{{ $full($total['received']) }} of {{ $full($total['value']) }}</span>
            </div>
            <div class="mt-3 h-3 overflow-hidden rounded-full bg-panel-muted" role="img" aria-label="Executed: {{ $pct($total['pct']) }}">
                <div class="h-full rounded-full bg-brand-700" style="width: {{ $total['pct'] ?? 0 }}%"></div>
            </div>
        </section>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
            {{-- By status --}}
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">By status</h2>
                <table class="mt-3 w-full text-sm">
                    <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Status</th><th class="py-1 font-medium text-right">Orders</th><th class="py-1 font-medium text-right">Value</th><th class="py-1 font-medium text-right">Collected</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($statuses as $s)
                            <tr>
                                <td class="py-2"><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $tone($s['status']) }}">{{ \App\Services\OrderBook::statusLabel($s['status']) }}</span></td>
                                <td class="py-2 text-right tabular-nums">{{ number_format($s['count']) }}</td>
                                <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($s['value']) }}</td>
                                <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($s['received']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>

            {{-- By supervisor --}}
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">By supervisor</h2>
                <table class="mt-3 w-full text-sm">
                    <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Supervisor</th><th class="py-1 font-medium text-right">Orders</th><th class="py-1 font-medium text-right">Value</th><th class="py-1 font-medium text-right">Collected</th><th class="py-1 font-medium text-right">Executed</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($bySupervisor as $s)
                            <tr>
                                <td class="py-2">
                                    @if ($s['supervisor'])<a href="{{ $link(['supervisor_id' => (string) $s['supervisor']->id]) }}" class="text-brand-700 hover:underline">{{ $s['supervisor']->name }}</a>@else<span class="text-ink-muted">No supervisor</span>@endif
                                </td>
                                <td class="py-2 text-right tabular-nums">{{ number_format($s['count']) }}</td>
                                <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($s['value']) }}</td>
                                <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($s['received']) }}</td>
                                <td class="py-2 text-right tabular-nums font-medium">{{ $pct($s['pct']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        </div>

        {{-- By RM --}}
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm overflow-x-auto">
            <h2 class="font-medium text-ink">By RM</h2>
            <table data-stack class="mt-3 w-full text-sm">
                <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">RM</th><th class="py-1 font-medium">Supervisor</th><th class="py-1 font-medium text-right">Orders</th><th class="py-1 font-medium text-right">Value</th><th class="py-1 font-medium text-right">Collected</th><th class="py-1 font-medium text-right">Balance</th><th class="py-1 font-medium text-right">Executed</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($byRm as $r)
                        <tr>
                            <td class="py-2 whitespace-nowrap">{{ $r['rm']?->name ?? 'Not assigned' }}</td>
                            <td class="py-2 whitespace-nowrap text-ink-muted">{{ $r['supervisor']?->name ?? '—' }}</td>
                            <td class="py-2 text-right tabular-nums">{{ number_format($r['count']) }}</td>
                            <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($r['value']) }}</td>
                            <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($r['received']) }}</td>
                            <td class="py-2 text-right tabular-nums whitespace-nowrap">{{ $kes($r['balance']) }}</td>
                            <td class="py-2 text-right tabular-nums font-medium">{{ $pct($r['pct']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        {{-- Every order --}}
        <h2 class="mb-3 font-medium text-ink">Every order <span class="text-sm font-normal text-ink-faint">· stalled first, then the biggest balance</span></h2>
        <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint">
                    <tr>
                        <th class="px-4 py-2 font-medium">Order</th>
                        <th class="px-4 py-2 font-medium">Customer</th>
                        <th class="px-4 py-2 font-medium">RM / supervisor</th>
                        <th class="px-4 py-2 font-medium">Issued</th>
                        <th class="px-4 py-2 font-medium">Status</th>
                        <th class="px-4 py-2 font-medium text-right">Value</th>
                        <th class="px-4 py-2 font-medium text-right">Collected</th>
                        <th class="px-4 py-2 font-medium text-right">Balance</th>
                        <th class="px-4 py-2 font-medium">Executed</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($orders as $o)
                        <tr @class(['align-top hover:bg-panel-muted transition-colors', 'text-ink-muted' => $o['cancelled']])>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="font-medium">{{ $o['reference'] }}</span>
                                <span class="block text-xs text-ink-faint">{{ $o['kind'] === 'sale' ? 'Sale LSO (Lot 1)' : 'Disposal (Lot 2)' }}</span>
                            </td>
                            <td class="px-4 py-3 max-w-xs"><span class="line-clamp-2">{{ $o['customer'] }}</span><span class="block text-xs text-ink-faint line-clamp-2">{{ $o['client'] }}</span></td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $o['rm']?->name ?? '—' }}<span class="block text-xs text-ink-faint">{{ $o['supervisor']?->name ?? 'No supervisor' }}</span></td>
                            <td class="px-4 py-3 whitespace-nowrap tabular-nums">
                                {{ $o['date']?->format('d M Y') ?? '—' }}
                                @if ($o['days'] !== null)<span class="block text-xs text-ink-faint">{{ $o['days'] }} {{ $o['days'] === 1 ? 'day' : 'days' }} ago</span>@endif
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap">
                                <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $tone($o['status']) }}">{{ \App\Services\OrderBook::statusLabel($o['status']) }}</span>
                                @if ($o['stale'])<span class="mt-1 flex items-center gap-1 text-xs font-medium text-red-700"><x-icon name="alert-circle" :size="14" />Stalled</span>@endif
                            </td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $full($o['value']) }}</td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $full($o['received']) }}<span class="block text-xs text-ink-faint">{{ $o['items'] }} {{ $o['kind'] === 'sale' ? ($o['items'] === 1 ? 'payment' : 'payments') : ($o['items'] === 1 ? 'collection' : 'collections') }}</span></td>
                            <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ $full($o['balance']) }}</td>
                            <td class="px-4 py-3">
                                <span class="font-medium tabular-nums">{{ $pct($o['pct']) }}</span>
                                <span class="mt-1 block h-1.5 overflow-hidden rounded-full bg-panel-muted" aria-hidden="true"><span class="block h-full rounded-full bg-brand-700" style="width: {{ $o['pct'] ?? 0 }}%"></span></span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <p class="mt-6 flex items-start gap-2 text-sm text-ink-faint">
        <x-icon name="info" :size="16" />
        <span>Executed: the share of an order's value collected in payments Finance has confirmed (Lot 1 sale LSOs: confirmed payments; Lot 2 disposal orders: confirmed revenue). Stalled: issued {{ $stale }} or more days ago with nothing collected. Cancelled and rejected orders are listed but not counted in the totals. "—": an order with no value recorded yet (a sale LSO is KES 0 until an auction sets it).</span>
    </p>
</x-layout>
