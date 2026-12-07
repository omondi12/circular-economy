<x-layout :title="\App\Models\SalesRequest::TYPES[$type]">
    <x-page-header :title="\App\Models\SalesRequest::TYPES[$type].' · '.$client?->name"
        :subtitle="$type === 'job_order' ? 'Goes to the Head of Sales, then the Head of Execution and the Execution Admin.' : 'Goes to your supervisor, then the Head of Sales.'"
        :back="$type === 'job_order' ? route('job-orders.index') : route('pipeline.show', $opportunity)" :back-label="$type === 'job_order' ? 'Back to job orders' : 'Back to the opportunity'" />

    @if ($ask ?? null)
        <section class="mb-4 rounded-xl border border-border bg-brand-50 p-4 text-sm" aria-labelledby="ask-title">
            <h2 id="ask-title" class="font-medium text-ink">{{ $ask->rm?->name ?? 'The RM' }} asked for this job order · {{ $ask->created_at->format('d M Y') }}</h2>
            <p class="mt-1 whitespace-pre-line">{{ $ask->note }}</p>
            @if (! empty($ask->attachments))
                <p class="mt-1 text-xs">Their documents: @foreach ($ask->attachments as $i => $file)<a href="{{ route('job-orders.asks.attachment', [$ask, $i]) }}" class="text-brand-700 hover:underline">{{ $file['name'] }}</a>@if (! $loop->last) · @endif @endforeach</p>
            @endif
        </section>
    @endif

    <form method="POST" action="{{ route('approvals.store') }}" enctype="multipart/form-data" class="bg-panel border border-border rounded-xl p-5 shadow-sm">
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">
        <input type="hidden" name="opportunity_id" value="{{ $opportunity->id }}">
        @if ($ask ?? null)<input type="hidden" name="ask_id" value="{{ $ask->id }}">@endif
        @include('approvals._form')
        <div class="mt-5 flex justify-end"><button class="btn btn-primary">Submit for approval</button></div>
    </form>
</x-layout>
