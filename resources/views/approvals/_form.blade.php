@use('App\Support\SalesPipeline')
{{-- The request form's fields per type; $data holds a returned request's values. --}}
@php
    $v = fn (string $key, $default = '') => old($key, $data[$key] ?? $default);
@endphp

@if ($type === 'job_order')
    @php $c = $opportunity->client(); $rmUser = $opportunity->ownerRm(); @endphp
    <dl class="mb-5 grid grid-cols-2 sm:grid-cols-4 gap-3 rounded-lg bg-brand-50 p-4 text-sm">
        <div><dt class="text-ink-faint">Account</dt><dd class="font-medium">{{ $c?->name }}</dd></div>
        <div><dt class="text-ink-faint">Ministry / under</dt><dd>{{ $c instanceof \App\Models\StateCorporation ? $c->ministryDisplay() : ($c?->parent?->name ?? '—') }}</dd></div>
        <div><dt class="text-ink-faint">RM / supervisor</dt><dd>{{ $rmUser?->name ?? '—' }}<span class="block text-xs text-ink-faint">{{ $rmUser?->supervisor?->name ?? 'No supervisor' }}</span></dd></div>
        <div><dt class="text-ink-faint">Job order number</dt><dd>Given when the Head of Sales approves</dd></div>
    </dl>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        @if (! $opportunity->lot)
            <div><label for="lot" class="field-label">Lot *</label><select id="lot" name="lot" required class="field-control"><option value="">Select…</option>@foreach ([1, 2] as $l)<option value="{{ $l }}" @selected((int) $v('lot') === $l)>{{ SalesPipeline::LOTS[$l] }}</option>@endforeach</select></div>
        @else
            <div><span class="field-label">Lot</span><p class="text-sm py-2">{{ SalesPipeline::LOTS[$opportunity->lot] }}</p></div>
        @endif
        <div><label for="reference" class="field-label">LSO, award or contract reference *</label><input type="text" id="reference" name="reference" required value="{{ $v('reference') }}" class="field-control"></div>
        <div><label for="reference_date" class="field-label">Reference date *</label><input type="date" id="reference_date" name="reference_date" required max="{{ today()->toDateString() }}" value="{{ $v('reference_date') }}" class="field-control"></div>
        @if ((int) $opportunity->lot !== 2)
            {{-- Lot 1: the LSO, uploaded here by the Sales Admin (2026-12-07); WIC records it when the Head of Sales approves --}}
            <div class="sm:col-span-2 rounded-lg border border-border bg-gold-50 p-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                <p class="sm:col-span-2 text-xs text-ink-faint">{{ $opportunity->lot ? 'Lot 1' : 'Lot 1 only' }}: the LSO. Use its number as the reference above. Not needed if this LSO is already in WIC for this client.</p>
                <div><label for="lso_amount" class="field-label">Amount the materials are worth (KES)</label><input type="number" min="1" step="1" id="lso_amount" name="lso_amount" value="{{ $v('lso_amount') }}" class="field-control">
                    @error('lso_amount')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror</div>
                <div><label for="lso_document" class="field-label">LSO document (photo or scan, up to 5 MB)</label><input type="file" id="lso_document" name="lso_document" accept=".jpg,.jpeg,.png,.webp,.pdf" class="text-sm">
                    @if (! empty($data['lso_document']))<p class="mt-1 text-xs text-ink-faint">Already uploaded: {{ $data['lso_document']['name'] }}. Upload again only to replace it.</p>@endif
                    @error('lso_document')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror</div>
            </div>
        @endif
        <div><label for="start_date" class="field-label">Required start date</label><input type="date" id="start_date" name="start_date" value="{{ $v('start_date') }}" class="field-control"></div>
        <div class="sm:col-span-2"><label for="items" class="field-label">Asset or waste types and item details *</label><textarea id="items" name="items" rows="3" required class="field-control" placeholder="What is being disposed of: types, condition, counts">{{ $v('items') }}</textarea></div>
        <div><label for="quantity" class="field-label">Quantity</label><input type="number" step="0.01" min="0" id="quantity" name="quantity" value="{{ $v('quantity') }}" class="field-control"></div>
        <div><label for="unit" class="field-label">Unit</label><input type="text" id="unit" name="unit" value="{{ $v('unit') }}" placeholder="kg, items, tonnes" class="field-control"></div>
        <div><label for="frequency" class="field-label">Frequency or period</label><input type="text" id="frequency" name="frequency" value="{{ $v('frequency') }}" placeholder="One-off, monthly…" class="field-control"></div>
        <div><label for="planned_collections" class="field-label">Planned collections (Lot 2)</label><input type="number" min="1" id="planned_collections" name="planned_collections" value="{{ $v('planned_collections') }}" class="field-control"></div>
        <div><label for="location" class="field-label">Location(s) *</label><input type="text" id="location" name="location" required value="{{ $v('location') }}" class="field-control"></div>
        <div><label for="site_contact" class="field-label">Site contact (name and phone) *</label><input type="text" id="site_contact" name="site_contact" required value="{{ $v('site_contact') }}" class="field-control"></div>
        <div><label for="value" class="field-label">Order value, KES (Lot 2; Lot 1 is set by the auction)</label><input type="number" step="0.01" min="0" id="value" name="value" value="{{ $v('value') }}" class="field-control"></div>
        <div><label for="pricing_basis" class="field-label">Pricing basis</label><input type="text" id="pricing_basis" name="pricing_basis" value="{{ $v('pricing_basis') }}" class="field-control"></div>
        <div><label for="payment_terms" class="field-label">Payment terms</label><input type="text" id="payment_terms" name="payment_terms" value="{{ $v('payment_terms') }}" class="field-control"></div>
        <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="hazardous" value="1" @checked($v('hazardous'))> Hazardous materials</label>
        <div class="sm:col-span-2"><label for="special_requirements" class="field-label">Special handling and compliance</label><textarea id="special_requirements" name="special_requirements" rows="2" class="field-control">{{ $v('special_requirements') }}</textarea></div>
    </div>
@elseif ($type === 'closing')
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div><label for="closing_type" class="field-label">Closing type *</label><select id="closing_type" name="closing_type" required class="field-control"><option value="">Select…</option>@foreach (SalesPipeline::CLOSING_TYPES as $k => $t)<option value="{{ $k }}" @selected($v('closing_type') === $k)>{{ $t['label'] }}</option>@endforeach</select></div>
        <div><label for="revisit_date" class="field-label">Revisit date (dormant or not interested)</label><input type="date" id="revisit_date" name="revisit_date" min="{{ today()->addDay()->toDateString() }}" value="{{ $v('revisit_date') }}" class="field-control"></div>
        <div class="sm:col-span-2"><label for="reason" class="field-label">Reason *</label><textarea id="reason" name="reason" rows="3" required class="field-control">{{ $v('reason') }}</textarea></div>
        <div class="sm:col-span-2"><label for="competitor" class="field-label">Competitor or outcome, if lost</label><input type="text" id="competitor" name="competitor" value="{{ $v('competitor') }}" class="field-control"></div>
    </div>
@else
    <div><label for="reason" class="field-label">Why should this account be removed? *</label><textarea id="reason" name="reason" rows="3" required class="field-control">{{ $v('reason') }}</textarea></div>
    <p class="mt-2 text-xs text-ink-faint">Approved deletions archive the account: it stays in reports and the audit log. Not possible while it has a job order in execution, an unpaid LSO or another request waiting.</p>
@endif

<div class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
    <div class="sm:col-span-2"><label for="rm_comments" class="field-label">Your comments {{ $type === 'delete' ? '' : '*' }}</label><textarea id="rm_comments" name="rm_comments" rows="2" @if ($type !== 'delete') required @endif class="field-control">{{ $v('rm_comments') }}</textarea></div>
    <div class="sm:col-span-2"><label for="attachments" class="field-label">Attachments: LSO, award letter, contract, item list, photos (up to 10 files, 10 MB each)</label><input type="file" id="attachments" name="attachments[]" multiple class="text-sm py-1.5" accept=".pdf,.jpg,.jpeg,.png,.xls,.xlsx,.csv,.doc,.docx">@if (! empty($data['attachments']))<p class="text-xs text-ink-faint">Already attached and kept: {{ collect($data['attachments'])->pluck('name')->join(', ') }}</p>@endif</div>
</div>
