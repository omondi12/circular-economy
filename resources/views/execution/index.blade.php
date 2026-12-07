@use('App\Support\ExecutionPipeline')
@use('App\Support\SalesPipeline')
<x-layout title="Execution">
    
    <x-page-header title="Execution" :subtitle="number_format($jobOrders->count()).' job order(s). Approved job orders arrive here from Sales.'">
        <x-slot:actions><a href="{{ route('lso-execution.index') }}" class="btn btn-secondary">Execution dashboard</a></x-slot:actions>
    </x-page-header>

    <form method="GET" action="{{ route('execution.index') }}" class="mb-4 bg-panel border border-border rounded-xl p-4 shadow-sm flex flex-wrap gap-3 items-end">
        <div><label for="lot" class="field-label">Lot</label><select id="lot" name="lot" class="field-control"><option value="">All</option>@foreach ([1, 2] as $l)<option value="{{ $l }}" @selected($filters['lot'] === $l)>{{ SalesPipeline::LOTS[$l] }}</option>@endforeach</select></div>
        <div><label for="status" class="field-label">Status</label><select id="status" name="status" class="field-control"><option value="">Open (in progress, on hold)</option>@foreach (ExecutionPipeline::STATUSES as $v => $t)<option value="{{ $v }}" @selected($filters['status'] === $v)>{{ $t }}</option>@endforeach</select></div>
        <div><label for="manager_id" class="field-label">Execution Manager</label><select id="manager_id" name="manager_id" class="field-control"><option value="">All</option>@foreach ($managers as $m)<option value="{{ $m->id }}" @selected($filters['manager_id'] === $m->id)>{{ $m->name }}</option>@endforeach</select></div>
        <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="unassigned" value="1" @checked($filters['unassigned'])> Unassigned only</label>
        <button class="btn btn-primary">Filter</button>
    </form>

    @if ($plansToReview->isNotEmpty())
        <section class="mb-6 rounded-xl border border-border bg-gold-50 p-5">
            <h2 class="font-medium text-ink">Execution plans to review <span class="text-ink-faint tabular-nums">{{ $plansToReview->count() }}</span></h2>
            <p class="text-xs text-ink-faint">Sent by the Execution Managers. Approve each one or return it with a comment; its dates become the job order's SLA.</p>
            <ul class="mt-3 divide-y divide-border text-sm">
                @foreach ($plansToReview as $plan)
                    <li class="py-3 flex flex-wrap items-center justify-between gap-3">
                        <span><a href="{{ route('execution.show', $plan->jobOrder) }}" class="font-medium text-brand-700 hover:underline">{{ $plan->jobOrder->number }}</a> · {{ $plan->jobOrder->client()?->name }}
                            <span class="block text-xs text-ink-faint">{{ $plan->start_date->format('d M Y') }} to {{ $plan->end_date->format('d M Y') }} · {{ count($plan->milestones) }} milestone(s) · from {{ $plan->submitter?->name ?? '—' }}</span></span>
                        <a href="{{ route('execution.show', $plan->jobOrder) }}#plan-title" class="btn btn-secondary">Review</a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($toApprove->isNotEmpty())
        <section class="mb-6 rounded-xl border border-border bg-gold-50 p-5">
            <h2 class="font-medium text-ink">Waiting for your approval <span class="text-ink-faint tabular-nums">{{ $toApprove->count() }}</span></h2>
            <p class="text-xs text-ink-faint">Approved by the Head of Sales. Approve to send it to the Execution Admin to assign; open it to reject it with the reason.</p>
            <ul class="mt-3 divide-y divide-border text-sm">
                @foreach ($toApprove as $jo)
                    <li class="py-3 flex flex-wrap items-center justify-between gap-3">
                        <span><a href="{{ route('execution.show', $jo) }}" class="font-medium text-brand-700 hover:underline">{{ $jo->number }}</a> · {{ $jo->client()?->name }} · Lot {{ $jo->lot }}<span class="block text-xs text-ink-faint">From {{ $jo->rm?->name ?? '—' }} · {{ $jo->created_at->format('d M Y') }}</span></span>
                        <form method="POST" action="{{ route('execution.approve', $jo) }}">
                            @csrf
                            <button class="btn btn-primary">Approve</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($toAccept->isNotEmpty())
        <section class="mb-6 rounded-xl border border-border bg-gold-50 p-5">
            <h2 class="font-medium text-ink">Waiting to be assigned <span class="text-ink-faint tabular-nums">{{ $toAccept->count() }}</span></h2>
            <p class="text-xs text-ink-faint">Approved by the Head of Execution. Each has an Execution Manager proposed automatically (the one with the fewest open job orders); assign it or choose another.</p>
            <ul class="mt-3 divide-y divide-border text-sm">
                @foreach ($toAccept as $jo)
                    <li class="py-3 flex flex-wrap items-center justify-between gap-3">
                        <span><a href="{{ route('execution.show', $jo) }}" class="font-medium text-brand-700 hover:underline">{{ $jo->number }}</a> · {{ $jo->client()?->name }} · Lot {{ $jo->lot }}<span class="block text-xs text-ink-faint">From {{ $jo->rm?->name ?? '—' }} · approved by {{ $jo->executionApprover?->name ?? '—' }} {{ $jo->execution_approved_at?->format('d M Y') }}</span></span>
                        <form method="POST" action="{{ route('execution.accept', $jo) }}" class="flex flex-wrap items-center gap-2">
                            @csrf
                            <select name="execution_manager_id" class="field-control" aria-label="Execution Manager">@foreach ($managers as $m)<option value="{{ $m->id }}" @selected($jo->execution_manager_id === $m->id)>{{ $m->name }}{{ $jo->execution_manager_id === $m->id ? ' (proposed)' : '' }}</option>@endforeach</select>
                            <button class="btn btn-primary">Assign</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if ($jobOrders->isEmpty())
        <x-empty-state title="No job orders match." />
    @else
        <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint"><tr><th class="px-4 py-2 font-medium">Job order</th><th class="px-4 py-2 font-medium">Client</th><th class="px-4 py-2 font-medium">Stage</th><th class="px-4 py-2 font-medium">Progress</th><th class="px-4 py-2 font-medium">Collections</th><th class="px-4 py-2 font-medium">Execution Manager</th><th class="px-4 py-2 font-medium">From sales</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @foreach ($jobOrders as $jo)
                        @php $p = $jo->progress(); @endphp
                        <tr class="align-top hover:bg-panel-muted transition-colors">
                            <td class="px-4 py-3 whitespace-nowrap"><a href="{{ route('execution.show', $jo) }}" class="font-medium text-brand-700 hover:underline">{{ $jo->number }}</a><span class="block text-xs text-ink-faint">Lot {{ $jo->lot }} · {{ $jo->created_at->format('d M Y') }}</span></td>
                            <td class="px-4 py-3">{{ $jo->client()?->name }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $jo->stageLabel() }}<span class="block text-xs text-ink-faint">{{ $jo->statusLabel() }} · {{ $jo->daysInStage() }}d</span>@if ($jo->isStalled())<span class="block text-xs font-medium text-red-700">Stalled</span>@endif</td>
                            <td class="px-4 py-3"><span class="tabular-nums">{{ $p['done'] }}/{{ $p['total'] }}</span><span class="mt-1 block h-1.5 w-24 overflow-hidden rounded-full bg-panel-muted" aria-hidden="true"><span class="block h-full rounded-full bg-brand-700" style="width: {{ $p['pct'] }}%"></span></span></td>
                            <td class="px-4 py-3 tabular-nums whitespace-nowrap">{{ $jo->collections_count }}{{ $jo->planned_collections ? ' of '.$jo->planned_collections : '' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $jo->executionManager?->name ?? 'Unassigned' }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-ink-muted">{{ $jo->rm?->name ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-layout>
