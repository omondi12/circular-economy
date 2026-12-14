@use('App\Support\SalesPipeline')
<x-layout title="My Day">
    
    <x-page-header title="My Day" :subtitle="'What needs you today across your '.number_format($opportunityCount).' open opportunities.'">
        <x-slot:actions><a href="{{ route('pipeline.index') }}" class="btn btn-secondary">Pipeline</a></x-slot:actions>
    </x-page-header>

    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-6">
        <x-stat-tile label="Overdue actions" icon="alert-triangle" tone="rose" :value="$overdue->count()" />
        <x-stat-tile label="Due today" icon="calendar" tone="gold" :value="$today->count()" />
        <x-stat-tile label="Stale" icon="clock" tone="violet" :value="$stale->count()" :hint="'No activity in '.SalesPipeline::STALE_DAYS.'+ days'" />
        <x-stat-tile label="Lot to classify" icon="filter" tone="teal" :value="$unclassified->count()" />
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        @foreach (['Overdue next actions' => [$overdue, 'Nothing overdue.'], 'Due today' => [$today, 'Nothing due today.'], 'Next 7 days' => [$upcoming, 'Nothing in the next week.']] as $title => [$actions, $empty])
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">{{ $title }} <span class="text-ink-faint tabular-nums">{{ $actions->count() }}</span></h2>
                @include('pipeline.partials.actions', ['actions' => $actions, 'empty' => $empty])
            </section>
        @endforeach

        @if ($comments->isNotEmpty() || $requests->isNotEmpty())
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">From the Head of Sales</h2>
                <ul class="mt-3 divide-y divide-border text-sm">
                    @foreach ($requests as $r)
                        <li class="py-2"><a href="{{ route('approvals.show', $r) }}" class="text-brand-700 hover:underline">{{ \App\Models\SalesRequest::TYPES[$r->type] }} returned</a>: fix and send again.</li>
                    @endforeach
                    @foreach ($comments as $comment)
                        <li class="py-2 flex flex-wrap items-start justify-between gap-2">
                            <span><span class="font-medium">{{ $comment->user?->name }}</span> on {{ $comment->report?->client?->name }} ({{ $comment->report?->report_date?->format('d M') }}): {{ $comment->body }}</span>
                            <form method="POST" action="{{ route('report-comments.acknowledge', $comment) }}">@csrf<button class="text-xs text-brand-700 hover:underline">Acknowledge</button></form>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @foreach (['Stale: no activity lately' => $stale, 'Lot not recorded: pick Lot 1 or 2 in your next report' => $unclassified, 'Check the migrated stage' => $review, 'No next action set' => $withoutNextAction] as $title => $list)
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">{{ $title }} <span class="text-ink-faint tabular-nums">{{ $list->count() }}</span></h2>
                <ul class="mt-3 divide-y divide-border text-sm">
                    @forelse ($list as $o)
                        <li class="py-2 flex flex-wrap justify-between gap-2"><a href="{{ route('pipeline.show', $o) }}" class="text-brand-700 hover:underline">{{ $o->client()?->name }}</a><span class="text-ink-faint">{{ $o->stageLabel() }} · {{ $o->last_activity_at?->format('d M Y') ?? 'no activity' }}</span></li>
                    @empty
                        <li class="py-2 text-ink-muted">None.</li>
                    @endforelse
                </ul>
            </section>
        @endforeach
    </div>
</x-layout>
