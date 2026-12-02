@props(['summary', 'title' => 'Sales Pipeline'])

{{-- The sales pipeline at a glance (2026-12-02, the boss): open opportunities at each stage; Closing ends as a job
     order or dropped. $summary comes from OpportunityService::stageSummary(), already scoped to the viewer. --}}
@php
    use App\Support\SalesPipeline;

    $tiles = [
        SalesPipeline::PROSPECTING => ['icon' => 'search', 'tone' => 'green', 'hint' => 'Finding the contact and need'],
        SalesPipeline::ENGAGEMENT => ['icon' => 'user', 'tone' => 'teal', 'hint' => 'Talking to the client'],
        SalesPipeline::PROPOSAL => ['icon' => 'file-text', 'tone' => 'violet', 'hint' => 'Proposal sent, compliance in progress'],
        SalesPipeline::NEGOTIATION => ['icon' => 'scale', 'tone' => 'gold', 'hint' => 'Agreeing the terms'],
        SalesPipeline::CONTRACTING => ['icon' => 'stamp', 'tone' => 'teal', 'hint' => 'Award or LSO being secured'],
    ];
@endphp

<div class="flex items-baseline justify-between gap-3">
    <h2 class="section-title">{{ $title }}</h2>
    <a href="{{ route('pipeline.index') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium whitespace-nowrap">Open the pipeline →</a>
</div>
<div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-4 mb-8">
    @foreach ($tiles as $stage => $tile)
        <x-stat-tile :label="SalesPipeline::STAGES[$stage]" :icon="$tile['icon']" :tone="$tile['tone']" :value="number_format($summary['stages'][$stage] ?? 0)" :hint="$tile['hint']" :href="route('pipeline.index', ['stage' => $stage])" />
    @endforeach
    <x-stat-tile label="Closing" icon="circle-check" tone="rose"
        :value="number_format($summary['stages'][SalesPipeline::CLOSING] ?? 0)"
        :hint="number_format($summary['won']).' became job orders · '.number_format($summary['dropped']).' dropped'"
        :href="route('pipeline.index', ['stage' => SalesPipeline::CLOSING])" />
</div>
