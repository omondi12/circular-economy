{{--
    The business flow and the qualified opportunities (2026-11-30, the boss): where things stand now from contact to
    Finance, counted from the records, then the clients qualified and approaching handover to Execution.
    <x-business-flow :flow="$flow" />
    :qualified="false" leaves out the qualified opportunities and clients (the execution dashboard, 2026-12-07).
--}}
@props(['flow', 'title' => 'Business flow', 'qualified' => true])

<section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-label="{{ $title }}">
    <h2 class="font-medium text-ink">{{ $title }} <span class="text-sm font-normal text-ink-faint">· where things stand now</span></h2>
    <ol class="mt-3 grid grid-cols-2 sm:grid-cols-3 gap-2">
        @foreach ($flow['steps'] as $step)
            <li @class(['rounded-lg border px-3 py-2', 'border-brand-600 bg-brand-50' => $step['key'] === 'qualified' || $step['key'] === 'opportunity', 'border-border' => ! in_array($step['key'], ['qualified', 'opportunity'], true)])>
                <span class="block text-xs uppercase tracking-wide text-ink-faint">{{ $loop->iteration }} · {{ $step['label'] }}</span>
                <span class="block text-2xl font-semibold tabular-nums text-ink">{{ number_format($step['count']) }}</span>
                <span class="block text-xs text-ink-faint">{{ $step['hint'] }}</span>
            </li>
        @endforeach
    </ol>

    @if ($qualified)
    <div class="mt-5 grid grid-cols-1 lg:grid-cols-3 gap-4">
        <div class="rounded-lg bg-brand-50 p-4 text-sm">
            <h3 class="font-medium text-brand-800">Qualified business opportunities</h3>
            <p class="mt-1 text-ink-muted">About to enter the execution stage:</p>
            <ul class="mt-2 flex flex-col gap-1 text-ink">
                <li>Contact established</li>
                <li>Client assessed and qualified</li>
                <li>Genuine business opportunity identified</li>
                <li>Being prepared for handover to Execution</li>
            </ul>
            <p class="mt-2 text-xs text-ink-faint">Qualified is not business secured: that is an approved job order.</p>
        </div>
        <div class="lg:col-span-2 min-w-0">
            <h3 class="text-sm font-medium text-ink">Qualified clients <span class="text-ink-faint tabular-nums">{{ $flow['qualified']->count() }}</span></h3>
            <div class="mt-2 overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-ink-faint"><tr><th class="py-1 font-medium">Client</th><th class="py-1 font-medium">Lot</th><th class="py-1 font-medium">Stage</th><th class="py-1 font-medium">Readiness</th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($flow['qualified']->take(25) as $q)
                            <tr>
                                <td class="py-2">@auth<a href="{{ route('pipeline.show', $q['opportunity']) }}" class="text-brand-700 hover:underline">{{ $q['client']?->name }}</a>@else{{ $q['client']?->name }}@endauth</td>
                                <td class="py-2">{{ $q['opportunity']->lot ?: '—' }}</td>
                                <td class="py-2 whitespace-nowrap">{{ $q['opportunity']->stageLabel() }}</td>
                                <td class="py-2 text-ink-muted">{{ $q['readiness'] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-2 text-ink-muted">No client is qualified yet. A client becomes qualified when it reaches Negotiation.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($flow['qualified']->count() > 25)<p class="mt-2 text-xs text-ink-faint">Showing 25 of {{ $flow['qualified']->count() }}, furthest along first.</p>@endif
        </div>
    </div>
    @endif
</section>
