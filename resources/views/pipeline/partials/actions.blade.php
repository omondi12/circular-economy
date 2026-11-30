<ul class="mt-3 divide-y divide-border text-sm">
    @forelse ($actions as $action)
        <li class="py-2 flex flex-wrap items-start justify-between gap-2">
            <span>
                <a href="{{ route('pipeline.show', $action->opportunity) }}" class="font-medium text-brand-700 hover:underline">{{ $action->opportunity->client()?->name }}</a>
                <span class="block text-ink-muted">{{ \App\Support\SalesPipeline::ACTION_TYPES[$action->type] }}{{ $action->note ? ': '.$action->note : '' }}</span>
            </span>
            <span class="flex items-center gap-2 whitespace-nowrap">
                <span @class(['text-xs tabular-nums', 'text-red-700 font-medium' => $action->isOverdue(), 'text-ink-faint' => ! $action->isOverdue()])>{{ $action->due_date->format('d M Y') }}</span>
                <form method="POST" action="{{ route('next-actions.done', $action) }}">@csrf<button class="text-xs text-brand-700 hover:underline">Done</button></form>
            </span>
        </li>
    @empty
        <li class="py-2 text-ink-muted">{{ $empty }}</li>
    @endforelse
</ul>
