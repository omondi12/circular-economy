@use('App\Models\SalesRequest')
@use('App\Support\SalesPipeline')
<x-layout title="Job orders">
    <x-page-header title="Job orders" subtitle="Sales hands an account to Execution with a job order: the RM fills it, the Sales Admin checks it, the Head of Sales approves it, the Head of Execution approves it for execution, and the Execution Admin assigns its Execution Manager." />

    @if ($clients->isNotEmpty())
        <form method="POST" action="{{ route('job-orders.start') }}" class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
            @csrf
            <h2 class="w-full font-medium text-ink">New job order</h2>
            <div class="flex-1 min-w-0"><label for="client" class="field-label">Client</label>
                <select id="client" name="client" required class="field-control"><option value="">Choose one of your clients…</option>@foreach ($clients as $c)<option value="{{ $c['id'] }}">{{ $c['name'] }}</option>@endforeach</select></div>
            <div><label for="lot" class="field-label">Lot</label>
                <select id="lot" name="lot" required class="field-control">@foreach ([1, 2] as $l)<option value="{{ $l }}">{{ SalesPipeline::LOTS[$l] }}</option>@endforeach</select></div>
            <button class="btn btn-primary">Open the Job Order Form</button>
        </form>
    @endif

    <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
        <table data-stack class="w-full text-sm">
            <thead class="bg-brand-50 text-left text-ink-faint"><tr><th class="px-4 py-2 font-medium">Client</th><th class="px-4 py-2 font-medium">Lot</th><th class="px-4 py-2 font-medium">RM</th><th class="px-4 py-2 font-medium">Where it is</th><th class="px-4 py-2 font-medium">Sent</th></tr></thead>
            <tbody class="divide-y divide-border">
                @forelse ($requests as $r)
                    <tr class="align-top">
                        <td class="px-4 py-3"><a href="{{ route('approvals.show', $r) }}" class="font-medium text-brand-700 hover:underline">{{ $r->client()?->name }}</a><span class="block text-xs text-ink-faint">{{ $r->data['reference'] ?? '' }}</span></td>
                        <td class="px-4 py-3">{{ $r->data['lot'] ?? '—' }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ $r->submitter?->name }}</td>
                        <td class="px-4 py-3">
                            @if ($r->jobOrder)
                                <a href="{{ route('execution.show', $r->jobOrder) }}" class="text-brand-700 hover:underline">{{ $r->jobOrder->number }}</a>
                                <span class="block text-xs text-ink-faint">{{ $r->jobOrder->accepted_at ? $r->jobOrder->stageLabel().' · '.($r->jobOrder->executionManager?->name ?? 'unassigned') : ($r->jobOrder->execution_approved_at ? 'With the Execution Admin to assign' : 'Waiting for the Head of Execution') }}</span>
                            @else
                                {{ SalesRequest::STATUSES[$r->status] }}
                            @endif
                        </td>
                        <td class="px-4 py-3 whitespace-nowrap tabular-nums">{{ $r->submitted_at?->format('d M Y') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-4 text-ink-muted">No job orders yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-layout>
