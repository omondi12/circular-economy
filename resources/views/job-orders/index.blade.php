@use('App\Models\JobOrderAsk')
@use('App\Models\SalesRequest')
@use('App\Support\SalesPipeline')
<x-layout title="Job orders">
    <x-page-header title="Job orders" :subtitle="$fills
        ? 'RMs ask you for job orders here. Fill each one in (with the LSO for Lot 1): it goes to the Head of Sales, then the Head of Execution, then the Execution Admin assigns its Execution Manager.'
        : 'The Sales Admin fills in job orders and uploads the LSO. Ask them for one for your client here, with what they need to know and the documents you have.'" />

    @if ($fills)
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="asks-title">
            <h2 id="asks-title" class="font-medium text-ink">Requests from RMs <span class="text-ink-faint tabular-nums">{{ $asks->count() }}</span></h2>
            @if ($asks->isEmpty())
                <p class="mt-2 text-sm text-ink-muted">No RM is waiting for a job order.</p>
            @else
                <ul class="mt-3 divide-y divide-border text-sm">
                    @foreach ($asks as $ask)
                        <li class="py-3 flex flex-col gap-2" x-data="{ declining: false }">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 flex-1">
                                    <p class="font-medium text-ink">{{ $ask->client()?->name ?? 'Client removed' }} · {{ SalesPipeline::LOTS[$ask->lot] }}</p>
                                    <p class="text-xs text-ink-faint">From {{ $ask->rm?->name ?? '—' }} · {{ $ask->created_at->format('d M Y H:i') }}</p>
                                    <p class="mt-1 whitespace-pre-line">{{ $ask->note }}</p>
                                    @if (! empty($ask->attachments))
                                        <p class="mt-1 text-xs">@foreach ($ask->attachments as $i => $file)<a href="{{ route('job-orders.asks.attachment', [$ask, $i]) }}" class="text-brand-700 hover:underline">{{ $file['name'] }}</a>@if (! $loop->last) · @endif @endforeach</p>
                                    @endif
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    @if ($ask->client())
                                        <form method="POST" action="{{ route('job-orders.start') }}">
                                            @csrf
                                            <input type="hidden" name="client" value="{{ ($ask->state_corporation_id ? 'sc-' : 'ge-').($ask->state_corporation_id ?? $ask->government_entity_id) }}">
                                            <input type="hidden" name="lot" value="{{ $ask->lot }}">
                                            <input type="hidden" name="ask" value="{{ $ask->id }}">
                                            <button class="btn btn-primary">Fill in the job order</button>
                                        </form>
                                    @endif
                                    <button type="button" class="btn btn-secondary" x-on:click="declining = ! declining" x-bind:aria-expanded="declining">Decline</button>
                                </div>
                            </div>
                            <form method="POST" action="{{ route('job-orders.asks.decline', $ask) }}" x-show="declining" x-cloak class="flex flex-wrap items-end gap-2">
                                @csrf
                                <div class="flex-1 min-w-[16rem]">
                                    <label for="decline-{{ $ask->id }}" class="field-label">Why? The RM sees this</label>
                                    <input id="decline-{{ $ask->id }}" name="reason" required minlength="5" maxlength="1000" class="field-control w-full">
                                </div>
                                <button class="btn btn-danger">Decline</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($clients->isNotEmpty())
            <form method="POST" action="{{ route('job-orders.start') }}" class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
                @csrf
                <h2 class="w-full font-medium text-ink">New job order</h2>
                <div class="flex-1 min-w-0"><label for="client" class="field-label">Client</label>
                    <select id="client" name="client" required class="field-control"><option value="">Choose the client…</option>@foreach ($clients as $c)<option value="{{ $c['id'] }}">{{ $c['name'] }}</option>@endforeach</select></div>
                <div><label for="lot" class="field-label">Lot</label>
                    <select id="lot" name="lot" required class="field-control">@foreach ([1, 2] as $l)<option value="{{ $l }}">{{ SalesPipeline::LOTS[$l] }}</option>@endforeach</select></div>
                <button class="btn btn-primary">Open the Job Order Form</button>
            </form>
        @endif
    @else
        @if ($clients->isNotEmpty())
            <form method="POST" action="{{ route('job-orders.ask') }}" enctype="multipart/form-data" class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-col gap-3">
                @csrf
                <h2 class="font-medium text-ink">Ask the Sales Admin for a job order</h2>
                <div class="flex flex-wrap items-end gap-3">
                    <div class="flex-1 min-w-0"><label for="client" class="field-label">Client</label>
                        <select id="client" name="client" required class="field-control"><option value="">Choose one of your clients…</option>@foreach ($clients as $c)<option value="{{ $c['id'] }}" @selected(old('client') === $c['id'])>{{ $c['name'] }}</option>@endforeach</select></div>
                    <div><label for="lot" class="field-label">Lot</label>
                        <select id="lot" name="lot" required class="field-control">@foreach ([1, 2] as $l)<option value="{{ $l }}" @selected((int) old('lot') === $l)>{{ SalesPipeline::LOTS[$l] }}</option>@endforeach</select></div>
                </div>
                @error('client')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div>
                    <label for="note" class="field-label">What the Sales Admin needs to know</label>
                    <textarea id="note" name="note" rows="3" required minlength="10" maxlength="2000" class="field-control" placeholder="The LSO or award reference, what is being disposed of, where, and the site contact">{{ old('note') }}</textarea>
                    @error('note')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="attachments" class="field-label">Documents: the LSO, award letter, contract, item list, photos (up to 10 files)</label>
                    <input id="attachments" type="file" name="attachments[]" multiple class="text-sm">
                    @error('attachments.*')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <button class="btn btn-primary self-start">Send to the Sales Admin</button>
            </form>
        @endif

        @if ($asks->isNotEmpty())
            <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="my-asks">
                <h2 id="my-asks" class="font-medium text-ink">Your requests to the Sales Admin</h2>
                <ul class="mt-3 divide-y divide-border text-sm">
                    @foreach ($asks as $ask)
                        <li class="py-3 flex flex-wrap items-start justify-between gap-3">
                            <span class="min-w-0 flex-1">
                                <span class="font-medium">{{ $ask->client()?->name ?? 'Client removed' }} · {{ SalesPipeline::LOTS[$ask->lot] }}</span>
                                <span class="block text-xs text-ink-faint">Sent {{ $ask->created_at->format('d M Y') }}@if ($ask->handled_at) · {{ $ask->handler?->name }} {{ $ask->handled_at->format('d M Y') }}@endif</span>
                                @if ($ask->status === 'declined')<span class="block text-xs text-red-700">{{ $ask->decline_reason }}</span>@endif
                            </span>
                            @if ($ask->salesRequest)
                                <a href="{{ route('approvals.show', $ask->salesRequest) }}" class="text-brand-700 hover:underline whitespace-nowrap">{{ $ask->salesRequest->jobOrder?->number ?? SalesRequest::STATUSES[$ask->salesRequest->status] }}</a>
                            @else
                                <span @class(['whitespace-nowrap text-xs font-medium', 'text-gold-700' => $ask->isOpen(), 'text-red-700' => $ask->status === 'declined'])>{{ JobOrderAsk::STATUSES[$ask->status] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    @endif

    <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
        <table data-stack class="w-full text-sm">
            <thead class="bg-brand-50 text-left text-ink-faint"><tr><th class="px-4 py-2 font-medium">Client</th><th class="px-4 py-2 font-medium">Lot</th><th class="px-4 py-2 font-medium">RM</th><th class="px-4 py-2 font-medium">Where it is</th><th class="px-4 py-2 font-medium">Sent</th></tr></thead>
            <tbody class="divide-y divide-border">
                @forelse ($requests as $r)
                    <tr class="align-top">
                        <td class="px-4 py-3"><a href="{{ route('approvals.show', $r) }}" class="font-medium text-brand-700 hover:underline">{{ $r->client()?->name }}</a><span class="block text-xs text-ink-faint">{{ $r->data['reference'] ?? '' }}</span></td>
                        <td class="px-4 py-3">{{ $r->data['lot'] ?? '—' }}</td>
                        <td class="px-4 py-3 whitespace-nowrap">{{ ($r->rm ?? $r->submitter)?->name }}@if ($r->rm_id && $r->rm_id !== $r->submitted_by)<span class="block text-xs text-ink-faint">filled in by {{ $r->submitter?->name }}</span>@endif</td>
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
