<x-layout :title="\App\Models\SalesRequest::TYPES[$type]">
    <x-page-header :title="\App\Models\SalesRequest::TYPES[$type].' · '.$client?->name" subtitle="Goes to your supervisor, then the Head of Sales." :back="route('pipeline.show', $opportunity)" back-label="Back to the opportunity" />
    <form method="POST" action="{{ route('approvals.store') }}" enctype="multipart/form-data" class="bg-panel border border-border rounded-xl p-5 shadow-sm">
        @csrf
        <input type="hidden" name="type" value="{{ $type }}">
        <input type="hidden" name="opportunity_id" value="{{ $opportunity->id }}">
        @include('approvals._form')
        <div class="mt-5 flex justify-end"><button class="btn btn-primary">Submit for approval</button></div>
    </form>
</x-layout>
