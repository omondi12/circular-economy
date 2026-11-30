@use('App\Support\SalesPipeline')
<x-layout title="Review queue">
    
    <x-page-header title="Review queue" subtitle="Reports to review, decisions waiting for you, and accounts that need attention.">
        <x-slot:actions><a href="{{ route('approvals.index') }}" class="btn btn-secondary">Approvals ({{ $pendingRequests->count() }})</a></x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6">
        <x-stat-tile label="Reports to review" icon="file-text" tone="green" :value="$reports->count()" hint="Last 30 days" />
        <x-stat-tile label="Go/No-Go" icon="stamp" tone="gold" :value="$goNoGo->count()" />
        <x-stat-tile label="Asking for help" icon="alert-circle" tone="rose" :value="$needsHelp->count()" />
        <x-stat-tile label="RMs with no report" icon="user" tone="violet" :value="$quietRms->count()" hint="In the last 7 days" />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm lg:col-span-2">
            <h2 class="font-medium text-ink">Reports to review</h2>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($reports as $report)
                    <li class="py-3 grid grid-cols-1 lg:grid-cols-2 gap-3">
                        <div class="min-w-0">
                            <span class="font-medium">{{ $report->client?->name }}</span> · {{ $report->rm?->name }} · {{ $report->report_date->format('d M Y') }} · {{ $report->engagement_type }}
                            @if ($report->needs_help)<span class="ml-1 rounded-full px-2 py-0.5 bg-red-50 text-red-700 text-xs">Needs help</span>@endif
                            @if (! empty($report->intel['flag_duplicate']))<span class="ml-1 rounded-full px-2 py-0.5 bg-gold-100 text-gold-700 text-xs">Duplicate or reassign</span>@endif
                            <span class="block text-ink-muted">{{ $report->outcome }}</span>
                            @if ($report->blocker)<span class="block text-xs text-red-700">Blocker: {{ $report->blocker }}</span>@endif
                            <span class="block text-xs text-ink-faint">{{ $report->stageLine() }} · next: {{ $report->next_action ?? '—' }} {{ $report->follow_up_date?->format('d M Y') }}</span>
                            @if ($report->opportunity)<a href="{{ route('pipeline.show', $report->opportunity) }}" class="text-xs text-brand-700 hover:underline">Opportunity</a>@endif
                        </div>
                        <form method="POST" action="{{ route('reports.review', $report) }}" class="flex flex-col gap-2">
                            @csrf
                            <textarea name="comment" rows="2" class="field-control" placeholder="Comment for the RM (optional)" aria-label="Comment for the RM"></textarea>
                            <button class="btn btn-secondary self-start">Mark reviewed</button>
                        </form>
                    </li>
                @empty
                    <li class="py-2 text-ink-muted">Every recent report is reviewed.</li>
                @endforelse
            </ul>
        </section>

        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Go/No-Go decisions</h2>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($goNoGo as $o)
                    <li class="py-2"><a href="{{ route('pipeline.show', $o) }}" class="text-brand-700 hover:underline">{{ $o->client()?->name }}</a> · {{ SalesPipeline::LOTS[$o->lot] }}</li>
                @empty
                    <li class="py-2 text-ink-muted">None waiting.</li>
                @endforelse
            </ul>
        </section>

        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">RMs with no report in 7 days</h2>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($quietRms as $rm)
                    <li class="py-2"><a href="{{ route('pipeline.index', ['rm_id' => $rm->id]) }}" class="text-brand-700 hover:underline">{{ $rm->name }}</a></li>
                @empty
                    <li class="py-2 text-ink-muted">Everyone reported.</li>
                @endforelse
            </ul>
        </section>

        @if ($broad)
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">Needs reassignment <span class="text-ink-faint tabular-nums">{{ $orphans->count() }}</span></h2>
                <p class="text-xs text-ink-faint">No RM, a deactivated RM, or an RM with no supervisor. Reassign on Assign RMs.</p>
                <ul class="mt-3 divide-y divide-border text-sm">
                    @foreach ($orphans as $o)
                        <li class="py-2"><a href="{{ route('pipeline.show', $o) }}" class="text-brand-700 hover:underline">{{ $o->client()?->name }}</a> · {{ $o->ownerRm()?->name ?? 'No RM' }}</li>
                    @endforeach
                </ul>
            </section>
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">Follow-up dates to fix <span class="text-ink-faint tabular-nums">{{ $badDates->count() }}</span></h2>
                <p class="text-xs text-ink-faint">Before the report date or more than a year after it (likely a wrong year). Not changed automatically.</p>
                <ul class="mt-3 divide-y divide-border text-sm">
                    @foreach ($badDates as $r)
                        <li class="py-2">{{ $r->client?->name }} · {{ $r->rm?->name }} · reported {{ $r->report_date->format('d M Y') }}, follow-up {{ $r->follow_up_date->format('d M Y') }} @if (auth()->user()->isAdmin())<a href="{{ route('admin.reports.edit', $r) }}" class="text-brand-700 hover:underline">Fix</a>@endif</li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</x-layout>
