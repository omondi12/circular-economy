@use('App\Models\SalesRequest')
<x-layout title="Approvals">
    
    <x-page-header title="Approvals" :subtitle="$mine->count().' waiting for your decision. Each level has '.SalesRequest::SLA_WORKING_DAYS.' working days.'" />

    @if (auth()->user()->isAdmin())
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Stand-in approvers</h2>
            <p class="text-xs text-ink-faint">While the Sales Admin or the Head of Sales is away, someone else decides their requests. Each step says who they stood in for.</p>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($delegates as $d)
                    <li class="py-2 flex flex-wrap items-center justify-between gap-2"><span><span class="font-medium">{{ $d->delegate?->name }}</span> for {{ $d->user?->name }} · {{ $d->starts_on->format('d M Y') }} to {{ $d->ends_on->format('d M Y') }}</span>
                        <form method="POST" action="{{ route('approvals.delegates.destroy', $d) }}">@csrf @method('DELETE')<button class="text-xs text-brand-700 hover:underline">Remove</button></form></li>
                @empty
                    <li class="py-2 text-ink-muted">None.</li>
                @endforelse
            </ul>
            <form method="POST" action="{{ route('approvals.delegates.store') }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <div><label for="user_id" class="field-label">Away</label><select id="user_id" name="user_id" required class="field-control">@foreach ($approvers as $a)<option value="{{ $a->id }}">{{ $a->name }} ({{ $a->roleLabel() }})</option>@endforeach</select></div>
                <div><label for="delegate_id" class="field-label">Stand-in</label><select id="delegate_id" name="delegate_id" required class="field-control">@foreach ($staff as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select></div>
                <div><label for="starts_on" class="field-label">From</label><input type="date" id="starts_on" name="starts_on" required value="{{ today()->toDateString() }}" class="field-control"></div>
                <div><label for="ends_on" class="field-label">To</label><input type="date" id="ends_on" name="ends_on" required class="field-control"></div>
                <button class="btn btn-secondary">Add stand-in</button>
            </form>
        </section>
    @endif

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
