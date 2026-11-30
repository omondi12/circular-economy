@use('App\Models\SalesRequest')
<x-layout title="Approvals">
    
    <x-page-header title="Approvals" :subtitle="$mine->count().' waiting for your decision. Each level has '.SalesRequest::SLA_WORKING_DAYS.' working days.'" />

    @foreach (['Waiting for you' => $mine, 'All requests you can see' => $requests] as $title => $list)
        <h2 class="mb-3 font-medium text-ink">{{ $title }} <span class="text-ink-faint tabular-nums">{{ $list->count() }}</span></h2>
        <div class="mb-6 bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint"><tr><th class="px-4 py-2 font-medium">Request</th><th class="px-4 py-2 font-medium">Client</th><th class="px-4 py-2 font-medium">RM</th><th class="px-4 py-2 font-medium">Status</th><th class="px-4 py-2 font-medium">Submitted</th></tr></thead>
                <tbody class="divide-y divide-border">
                    @forelse ($list as $r)
                        <tr class="hover:bg-panel-muted transition-colors">
                            <td class="px-4 py-3"><a href="{{ route('approvals.show', $r) }}" class="font-medium text-brand-700 hover:underline">{{ SalesRequest::TYPES[$r->type] }}</a> <span class="text-xs text-ink-faint">v{{ $r->version }}</span></td>
                            <td class="px-4 py-3">{{ $r->client()?->name }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ $r->submitter?->name }}</td>
                            <td class="px-4 py-3 whitespace-nowrap">{{ SalesRequest::STATUSES[$r->status] }}@if ($r->isOverdue())<span class="block text-xs font-medium text-red-700">Past the SLA</span>@endif</td>
                            <td class="px-4 py-3 whitespace-nowrap tabular-nums">{{ $r->submitted_at?->format('d M Y H:i') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-4 text-ink-muted">None.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endforeach
</x-layout>
