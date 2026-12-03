<x-layout title="Chairman's Comments">
    <x-page-header
        title="Chairman's comments"
        subtitle="Write a comment on an RM's account. The RM sees it at the top of their dashboard, and you see here when they have read it."
        :back="route('admin.dashboard')"
        back-label="Back to admin"
    />

    <form method="POST" action="{{ route('admin.chairman-comments.store') }}" class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-col gap-3">
        @csrf
        <div>
            <label for="rm_id" class="field-label">RM</label>
            <select id="rm_id" name="rm_id" required class="field-control">
                <option value="">Choose the RM</option>
                @foreach ($rms as $rm)
                    <option value="{{ $rm->id }}" @selected((int) old('rm_id', $selected?->id) === $rm->id)>{{ $rm->name }}{{ $rm->supervisor ? ' · team of '.$rm->supervisor->name : '' }}</option>
                @endforeach
            </select>
            @error('rm_id')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <div>
            <label for="body" class="field-label">Comment</label>
            <textarea id="body" name="body" rows="4" required maxlength="3000" class="field-control">{{ old('body') }}</textarea>
            @error('body')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
        </div>
        <button class="btn btn-primary self-start">Send to the RM</button>
    </form>

    <section class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm" aria-labelledby="sent-title">
        <div class="px-5 py-4 border-b border-border flex flex-wrap items-center justify-between gap-3">
            <h2 id="sent-title" class="font-medium text-ink">{{ $selected ? 'Comments to '.$selected->name : 'Latest comments' }}</h2>
            @if ($selected)<a href="{{ route('admin.chairman-comments.index') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium">All RMs</a>@endif
        </div>
        @if ($comments->isEmpty())
            <p class="px-5 py-6 text-sm text-ink-muted">No comments yet.</p>
        @else
            <ul class="divide-y divide-border text-sm">
                @foreach ($comments as $comment)
                    <li class="px-5 py-4 flex flex-wrap items-start justify-between gap-3">
                        <div class="flex-1">
                            <p class="font-medium"><a href="{{ route('admin.chairman-comments.index', ['rm' => $comment->rm_id]) }}" class="text-brand-700 hover:underline">{{ $comment->rm?->name ?? 'RM removed' }}</a></p>
                            <p class="mt-1 whitespace-pre-line">{{ $comment->body }}</p>
                            <p class="mt-1 text-xs text-ink-faint">{{ $comment->author?->name ?? '—' }} · {{ $comment->created_at->format('d M Y H:i') }} ·
                                @if ($comment->read_at)<span class="text-brand-800">Read {{ $comment->read_at->format('d M Y H:i') }}</span>@else Not read yet @endif</p>
                        </div>
                        <form method="POST" action="{{ route('admin.chairman-comments.destroy', $comment) }}" onsubmit="return confirm('Remove this comment? The RM will no longer see it.')">
                            @csrf
                            @method('DELETE')
                            <button class="text-xs font-medium text-danger">Remove</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</x-layout>
