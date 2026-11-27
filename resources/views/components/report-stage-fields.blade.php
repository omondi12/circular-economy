{{--
    The report's lot and stage (2026-11-27, the boss): pick the lot, then the stage from that lot's pipeline - each
    main stage (Negotiation, Contracting, …) with its sub-stages - and, at Auction or Finance, the auction list or
    invoice. Posts lot, stage_choice ("main::sub") and document; the form needs enctype="multipart/form-data".
    <x-report-stage-fields :report="$report ?? null" />
--}}
@props(['report' => null])

@php
    use App\Support\ClientReportOptions;

    $lot = (int) old('lot', $report?->lot ?? 1);
    $choice = old('stage_choice', $report ? ($report->stage ?? 'negotiation').'::'.$report->current_stage : '');
    $pipelines = collect(ClientReportOptions::PIPELINES)->map(fn ($stages) => collect($stages)->values()->map(fn ($s, $i) => ['label' => 'Stage '.($i + 1).' · '.$s['label'], 'key' => array_keys($stages)[$i], 'subs' => $s['subs']])->all())->all();
@endphp

<div x-data="{ lot: {{ $lot }}, choice: @js($choice), pipelines: @js($pipelines), docs: @js(ClientReportOptions::DOCUMENT_STAGES), get doc() { return this.docs[this.choice.split('::')[0]] ?? null } }">
    <div class="grid grid-cols-1 sm:grid-cols-[220px_1fr] border-b border-border">
        <label for="lot" class="bg-gold-50 px-4 py-3 text-sm font-semibold text-ink-muted flex items-center">
            Lot <span class="text-danger ml-1">*</span>
        </label>
        <div class="px-4 py-2 flex flex-col justify-center">
            <select id="lot" name="lot" required x-model.number="lot" x-on:change="if (! pipelines[lot].some(s => s.subs.some(sub => s.key + '::' + sub === choice))) choice = ''" class="w-full border-0 focus:ring-0 text-sm py-1.5 px-0 text-ink">
                @foreach (ClientReportOptions::LOTS as $value => $label)
                    <option value="{{ $value }}" @selected($lot === $value)>{{ $label }}</option>
                @endforeach
            </select>
            @error('lot')
                <p class="text-xs text-danger mt-1">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-[220px_1fr] border-b border-border">
        <label for="stage_choice" class="bg-gold-50 px-4 py-3 text-sm font-semibold text-ink-muted flex items-center">
            Current Stage <span class="text-danger ml-1">*</span>
        </label>
        <div class="px-4 py-2 flex flex-col justify-center">
            {{-- The lot's main stages, each with its sub-stages; redrawn when the lot changes --}}
            <select id="stage_choice" name="stage_choice" required x-model="choice" class="w-full border-0 focus:ring-0 text-sm py-1.5 px-0 text-ink">
                <option value="">Select…</option>
                <template x-for="stage in pipelines[lot]" :key="lot + stage.key">
                    <optgroup :label="stage.label">
                        <template x-for="sub in stage.subs" :key="stage.key + sub">
                            <option :value="stage.key + '::' + sub" x-text="sub" :selected="stage.key + '::' + sub === choice"></option>
                        </template>
                    </optgroup>
                </template>
            </select>
            @error('stage_choice')
                <p class="text-xs text-danger mt-1">{{ $message }}</p>
            @enderror
        </div>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-[220px_1fr] border-b border-border" x-show="doc" x-cloak>
        <label for="document" class="bg-gold-50 px-4 py-3 text-sm font-semibold text-ink-muted flex items-center">
            <span x-text="doc ? 'Upload ' + doc.toLowerCase() : 'Document'">Document</span>
        </label>
        <div class="px-4 py-2 flex flex-col justify-center">
            <input type="file" id="document" name="document" accept=".pdf,.jpg,.jpeg,.png,.xls,.xlsx,.csv,.doc,.docx" class="w-full text-sm py-1.5 text-ink">
            <p class="text-xs text-ink-faint mt-1">Optional. PDF, image, Excel or Word, up to 10 MB.@if ($report?->document_path) Uploading a new one replaces <a href="{{ route('reports.document', $report) }}" class="underline">{{ $report->document_original_filename }}</a>.@endif</p>
            @error('document')
                <p class="text-xs text-danger mt-1">{{ $message }}</p>
            @enderror
        </div>
    </div>
</div>
