@use('App\Support\SalesPipeline')
<x-layout title="Pipeline">
    @php
        $link = fn (array $change) => route('pipeline.index', array_filter(array_merge($filters, $change), fn ($v) => $v !== null && $v !== ''));
        $flags = ['stale' => 'Stale', 'review' => 'Review stage', 'unclassified' => 'Lot to classify', 'go_no_go' => 'Go/No-Go pending', 'orphan' => 'Needs another RM', 'qualified' => 'Qualified (before execution)'];
    @endphp

    <x-page-header title="Pipeline" :subtitle="number_format($rows->count()).' open opportunit'.($rows->count() === 1 ? 'y' : 'ies').'. Each client and lot has one; its stage changes only on its page.'">
        <x-slot:actions>
            <a href="{{ route('pipeline.my-day') }}" class="btn btn-secondary">My Day</a>
            <a href="{{ route('approvals.index') }}" class="btn btn-secondary">Approvals</a>
        </x-slot:actions>
    </x-page-header>

    <form method="GET" action="{{ route('pipeline.index') }}" class="mb-4 bg-panel border border-border rounded-xl p-4 shadow-sm flex flex-wrap gap-3 items-end">
        <input type="hidden" name="view" value="{{ $filters['view'] }}">
        <div><label for="q" class="field-label">Client</label><input type="search" id="q" name="q" value="{{ $filters['q'] }}" class="field-control" placeholder="Search"></div>
        <div><label for="lot" class="field-label">Lot</label><select id="lot" name="lot" class="field-control"><option value="">All</option>@foreach (SalesPipeline::LOTS as $v => $t)<option value="{{ $v }}" @selected($filters['lot'] === $v)>{{ $t }}</option>@endforeach</select></div>
        <div><label for="stage" class="field-label">Stage</label><select id="stage" name="stage" class="field-control"><option value="">All</option>@foreach (SalesPipeline::STAGES as $v => $t)<option value="{{ $v }}" @selected($filters['stage'] === $v)>{{ $t }}</option>@endforeach</select></div>
        @if ($supervisors->isNotEmpty())
            <div><label for="supervisor_id" class="field-label">Supervisor</label><select id="supervisor_id" name="supervisor_id" class="field-control"><option value="">All</option>@foreach ($supervisors as $s)<option value="{{ $s->id }}" @selected($filters['supervisor_id'] === $s->id)>{{ $s->name }}</option>@endforeach</select></div>
        @endif
        @if ($rms->isNotEmpty())
            <div><label for="rm_id" class="field-label">RM</label><select id="rm_id" name="rm_id" class="field-control"><option value="">All</option>@foreach ($rms as $r)<option value="{{ $r->id }}" @selected($filters['rm_id'] === $r->id)>{{ $r->name }}</option>@endforeach</select></div>
        @endif
        <div><label for="flag" class="field-label">Show</label><select id="flag" name="flag" class="field-control"><option value="">Everything</option>@foreach ($flags as $v => $t)<option value="{{ $v }}" @selected($filters['flag'] === $v)>{{ $t }}</option>@endforeach</select></div>
        <button class="btn btn-primary">Filter</button>
        <a href="{{ $link(['view' => $filters['view'] === 'board' ? 'list' : 'board']) }}" class="btn btn-secondary">{{ $filters['view'] === 'board' ? 'List view' : 'Board view' }}</a>
    </form>

    @if ($rows->isEmpty())
        <x-empty-state title="No open opportunities match." />
    @elseif ($filters['view'] === 'board')
        <div class="overflow-x-auto">
            <div class="grid gap-3" style="grid-template-columns: repeat(6, minmax(220px, 1fr)); min-width: 1320px;">
                @foreach (SalesPipeline::STAGES as $key => $label)
                    @php $column = $byStage->get($key, collect()); @endphp
                    <section class="bg-panel-muted rounded-xl p-4 flex flex-col gap-2" aria-label="{{ $label }}">
                        <h2 class="flex items-baseline justify-between text-sm font-semibold text-ink">
                            <span>{{ SalesPipeline::stageIndex($key) + 1 }} · {{ $label }}</span>
                            <span class="tabular-nums text-ink-muted">{{ $column->count() }}</span>
                        </h2>
                        @foreach ($column->take(60) as $row)
                            <a href="{{ route('pipeline.show', $row['opportunity']) }}" class="block bg-panel border border-border rounded-lg px-3 py-2 text-sm hover:border-brand-300 transition-colors">
                                <span class="block font-medium text-ink line-clamp-2">{{ $row['client']?->name }}</span>
                                <span class="block text-xs text-ink-faint">{{ SalesPipeline::LOTS[$row['opportunity']->lot] }} · {{ $row['owner']?->name ?? 'No RM' }}</span>
                                <span class="mt-1 flex flex-wrap gap-1 text-xs">
                                    @if ($row['opportunity']->status !== 'active')<span class="rounded-full px-2 py-0.5 bg-gold-100 text-gold-700">{{ SalesPipeline::STATUSES[$row['opportunity']->status] }}</span>@endif
                                    @if ($row['overdue'])<span class="rounded-full px-2 py-0.5 bg-red-50 text-red-700">Overdue action</span>@endif
                                    @if ($row['stale'])<span class="rounded-full px-2 py-0.5 bg-red-50 text-red-700">Stale</span>@endif
                                    @if ($row['opportunity']->go_no_go === 'pending')<span class="rounded-full px-2 py-0.5 bg-gold-100 text-gold-700">Go/No-Go</span>@endif
                                    @if ($row['orphan'])<span class="rounded-full px-2 py-0.5 bg-red-50 text-red-700">Needs RM</span>@endif
                                    <span class="text-ink-faint">{{ $row['days'] }}d in stage</span>
                                </span>
                            </a>
                        @endforeach
                        @if ($column->count() > 60)
                            <a href="{{ $link(['stage' => $key, 'view' => 'list']) }}" class="text-xs text-brand-700 hover:underline">All {{ $column->count() }} in the list</a>
                        @endif
                    </section>
                @endforeach
            </div>
        </div>
    @else
        <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint">
                    <tr><th class="px-4 py-2 font-medium">Client</th><th class="px-4 py-2 font-medium">Lot</th><th class="px-4 py-2 font-medium">Stage</th><th class="px-4 py-2 font-medium">Status</th><th class="px-4 py-2 font-medium">RM / supervisor</th><th class="px-4 py-2 font-medium">Next action</th><th class="px-4 py-2 font-medium">Last activity</th></tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($rows as $row)
                        <tr class="align-top hover:bg-panel-muted transition-colors">
                            <td class="px-4 py-3"><a href="{{ route('pipeline.show', $row['opportunity']) }}" class="font-medium text-brand-700 hover:underline">{{ $row['client']?->name }}</a></td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $row['opportunity']->lot ?: 'To confirm' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $row['opportunity']->stageLabel() }}<span class="block text-xs text-ink-faint">{{ $row['days'] }} day(s)</span></td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ SalesPipeline::STATUSES[$row['opportunity']->status] }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $row['owner']?->name ?? 'No RM' }}<span class="block text-xs text-ink-faint">{{ $row['supervisor']?->name ?? 'No supervisor' }}</span></td>
                            <td class="px-4 py-3">@if ($row['next']){{ SalesPipeline::ACTION_TYPES[$row['next']->type] }}<span @class(['block text-xs', 'text-red-700 font-medium' => $row['overdue'], 'text-ink-faint' => ! $row['overdue']])>{{ $row['next']->due_date->format('d M Y') }}</span>@else<span class="text-red-700">None</span>@endif</td>
                            <td class="px-4 py-3 whitespace-nowrap tabular-nums">{{ $row['opportunity']->last_activity_at?->format('d M Y') ?? '—' }}@if ($row['stale'])<span class="block text-xs text-red-700">Stale</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layout>
