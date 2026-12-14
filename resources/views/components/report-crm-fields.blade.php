{{--
    The structured report's fields (2026-11-30, Prompt v2 section 6): the lot (which classifies a "to be confirmed"
    opportunity), the opportunity's stage shown read only, the activity outcome, a contact picked or added, disposal
    intelligence, documents, waiting-on, the dated next action and the outcome flags. The form needs
    enctype="multipart/form-data". <x-report-crm-fields :client="$client" />
--}}
@props(['client'])
@use('App\Support\SalesPipeline')

@php
    $opportunities = $client->opportunities()->get()->keyBy('lot');
    $contacts = \App\Models\Contact::where($client instanceof \App\Models\GovernmentEntity ? 'government_entity_id' : 'state_corporation_id', $client->id)->orderBy('name')->get();
    $defaultLot = (int) old('lot', $opportunities->keys()->first(fn ($l) => $l > 0) ?? '');
    $stages = $opportunities->map(fn ($o) => ['stage' => $o->stageLabel(), 'status' => SalesPipeline::STATUSES[$o->status] ?? $o->status, 'outcome' => $o->outcome ? SalesPipeline::OUTCOMES[$o->outcome] : null, 'days' => $o->daysInStage()]);
    // Contacts typed into earlier reports (before contacts were records), offered as suggestions: never saved until
    // the RM sends a report with one (2026-11-30, Prompt v2 section 12)
    $known = $contacts->map(fn ($c) => mb_strtolower(trim($c->name)))->all();
    $suggestions = $client->reports()->whereNull('contact_id')->whereNotNull('contact_person')->orderByDesc('report_date')->get(['contact_person', 'contact_person_phone'])
        ->unique(fn ($r) => mb_strtolower(trim($r->contact_person)))
        ->reject(fn ($r) => in_array(mb_strtolower(trim($r->contact_person)), $known, true) || trim($r->contact_person) === '')
        ->take(6)->values();
    $waiting = array_diff_key(SalesPipeline::STATUSES, [SalesPipeline::ACTIVE => true]);
    $row = 'grid grid-cols-1 sm:grid-cols-[220px_1fr] border-b border-border';
    $label = 'bg-gold-50 px-4 py-3 text-sm font-semibold text-ink-muted flex items-center';
    $cell = 'px-4 py-2 flex flex-col justify-center gap-1';
    $input = 'w-full border-0 focus:ring-0 text-sm py-1.5 px-0 text-ink placeholder:text-ink-faint';
@endphp

<div x-data="{ lot: '{{ $defaultLot ?: '' }}', stages: @js($stages), unclassified: @js($stages->has(0)), contact: '{{ old('contact_id', '') }}', notInterested: {{ old('not_interested') ? 'true' : 'false' }}, removal: {{ old('propose_removal') ? 'true' : 'false' }} }">
    <div class="{{ $row }}">
        <label for="activity_outcome" class="{{ $label }}">Activity outcome <span class="text-danger ml-1">*</span></label>
        <div class="{{ $cell }}">
            <select id="activity_outcome" name="activity_outcome" required class="{{ $input }}">
                <option value="">Select…</option>
                @foreach (SalesPipeline::ACTIVITY_OUTCOMES as $value => $text)
                    <option value="{{ $value }}" @selected(old('activity_outcome') === $value)>{{ $text }}</option>
                @endforeach
            </select>
            @error('activity_outcome')<p class="text-xs text-danger">{{ $message }}</p>@enderror
        </div>
    </div>

    <div class="{{ $row }}">
        <label for="lot" class="{{ $label }}">Lot <span class="text-danger ml-1">*</span></label>
        <div class="{{ $cell }}">
            <select id="lot" name="lot" required x-model="lot" class="{{ $input }}">
                <option value="">Select…</option>
                @foreach ([1, 2] as $value)
                    <option value="{{ $value }}" @selected($defaultLot === $value)>{{ SalesPipeline::LOTS[$value] }}</option>
                @endforeach
            </select>
            <p class="text-xs text-ink-faint" x-show="lot && stages[lot]" x-cloak>
                Stage now: <span class="font-medium text-ink" x-text="stages[lot] ? (stages[lot].outcome ?? stages[lot].stage) + ' · ' + stages[lot].status + ' · ' + stages[lot].days + ' day(s) in stage' : ''"></span>. A report doesn't change the stage; move it on the pipeline.
            </p>
            <p class="text-xs text-gold-700" x-show="lot && ! stages[lot] && unclassified" x-cloak>This client's lot was not recorded yet: this report classifies it.</p>
            <p class="text-xs text-ink-faint" x-show="lot && ! stages[lot] && ! unclassified" x-cloak>A new opportunity starts at Prospecting for this lot.</p>
            @error('lot')<p class="text-xs text-danger">{{ $message }}</p>@enderror
        </div>
    </div>

    <div class="{{ $row }}">
        <label for="contact_id" class="{{ $label }}">Contact</label>
        <div class="{{ $cell }}">
            <select id="contact_id" name="contact_id" x-model="contact" class="{{ $input }}">
                <option value="">Add a new contact (or leave blank)</option>
                @foreach ($contacts as $c)
                    <option value="{{ $c->id }}">{{ $c->name }}{{ $c->role_title ? ' · '.$c->role_title : '' }}{{ $c->is_decision_maker ? ' · decision-maker' : '' }}{{ $c->is_procurement ? ' · procurement' : '' }}</option>
                @endforeach
            </select>
            @if ($suggestions->isNotEmpty())
                <div x-show="! contact" class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="text-ink-faint">From earlier reports:</span>
                    @foreach ($suggestions as $s)
                        <button type="button" class="rounded-full border border-border px-2 py-0.5 hover:border-brand-300" x-on:click="$refs.contactName.value = @js($s->contact_person); $refs.contactPhone.value = @js((string) $s->contact_person_phone); $refs.contactName.dispatchEvent(new Event('input', { bubbles: true }))">{{ $s->contact_person }}{{ $s->contact_person_phone ? ' · '.$s->contact_person_phone : '' }}</button>
                    @endforeach
                </div>
            @endif
            <div x-show="! contact" class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <input type="text" id="contact_name" name="contact_name" x-ref="contactName" value="{{ old('contact_name') }}" placeholder="Name" class="{{ $input }}">
                <input type="text" id="contact_role" name="contact_role" value="{{ old('contact_role') }}" placeholder="Role, e.g. Procurement Manager" class="{{ $input }}">
                <input type="text" id="contact_phone" name="contact_phone" x-ref="contactPhone" value="{{ old('contact_phone') }}" placeholder="Phone" class="{{ $input }}">
                <input type="email" id="contact_email" name="contact_email" value="{{ old('contact_email') }}" placeholder="Email" class="{{ $input }}">
                <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="contact_procurement" value="1" @checked(old('contact_procurement'))> Procurement officer</label>
                <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="contact_decision_maker" value="1" @checked(old('contact_decision_maker'))> Decision-maker</label>
            </div>
            @error('contact_id')<p class="text-xs text-danger">{{ $message }}</p>@enderror
        </div>
    </div>

    <details class="border-b border-border" @if (old('procurement_route') || old('asset_types')) open @endif>
        <summary class="bg-gold-50 px-4 py-3 text-sm font-semibold text-ink-muted cursor-pointer">Disposal intelligence</summary>
        <div class="px-4 py-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div><label for="procurement_route" class="field-label">Procurement route</label>
                <select id="procurement_route" name="procurement_route" class="field-control"><option value="">—</option>@foreach (SalesPipeline::PROCUREMENT_ROUTES as $v => $t)<option value="{{ $v }}" @selected(old('procurement_route') === $v)>{{ $t }}</option>@endforeach</select></div>
            @foreach (['committee_status' => 'Disposal committee', 'bos_status' => 'Board of survey (BOS)', 'disposal_plan_status' => 'Disposal plan'] as $field => $text)
                <div><label for="{{ $field }}" class="field-label">{{ $text }}</label>
                    <select id="{{ $field }}" name="{{ $field }}" class="field-control"><option value="">—</option>@foreach (SalesPipeline::PROGRESS_STATES as $v => $t)<option value="{{ $v }}" @selected(old($field) === $v)>{{ $t }}</option>@endforeach</select></div>
            @endforeach
            <div><label for="asset_types" class="field-label">Asset or waste types</label><input type="text" id="asset_types" name="asset_types" value="{{ old('asset_types') }}" placeholder="e.g. old vehicles, e-waste" class="field-control"></div>
            <div><label for="rough_quantity" class="field-label">Rough quantity</label><input type="text" id="rough_quantity" name="rough_quantity" value="{{ old('rough_quantity') }}" placeholder="e.g. 12 vehicles, 3 tonnes" class="field-control"></div>
            <div><label for="estimated_value" class="field-label">Estimated value (KES)</label><input type="number" min="0" id="estimated_value" name="estimated_value" value="{{ old('estimated_value') }}" class="field-control"></div>
            <div><label for="expected_decision_date" class="field-label">Expected decision date</label><input type="date" id="expected_decision_date" name="expected_decision_date" value="{{ old('expected_decision_date') }}" class="field-control"></div>
            <div class="sm:col-span-2"><label for="competitors" class="field-label">Competitors mentioned</label><input type="text" id="competitors" name="competitors" value="{{ old('competitors') }}" class="field-control"></div>
            @error('expected_decision_date')<p class="text-xs text-danger sm:col-span-2">{{ $message }}</p>@enderror
        </div>
    </details>

    <div class="{{ $row }}">
        <span class="{{ $label }}">Documents</span>
        <div class="{{ $cell }}">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-1">
                @foreach (SalesPipeline::DOCUMENTS as $v => $t)
                    <span class="flex flex-wrap items-center gap-3 text-sm">{{ $t }}:
                        <label class="inline-flex items-center gap-1"><input type="checkbox" name="documents_sent[]" value="{{ $v }}" @checked(in_array($v, old('documents_sent', []), true))> sent</label>
                        <label class="inline-flex items-center gap-1"><input type="checkbox" name="documents_requested[]" value="{{ $v }}" @checked(in_array($v, old('documents_requested', []), true))> requested</label>
                    </span>
                @endforeach
            </div>
            <input type="file" id="document" name="document" accept=".pdf,.jpg,.jpeg,.png,.xls,.xlsx,.csv,.doc,.docx" class="text-sm py-1.5 text-ink">
            <p class="text-xs text-ink-faint">Optional attachment: PDF, image, Excel or Word, up to 10 MB.</p>
            @error('document')<p class="text-xs text-danger">{{ $message }}</p>@enderror
        </div>
    </div>

    <div class="{{ $row }}">
        <label for="waiting_on" class="{{ $label }}">Waiting on</label>
        <div class="{{ $cell }}">
            <select id="waiting_on" name="waiting_on" class="{{ $input }}">
                <option value="">Nobody: active</option>
                @foreach ($waiting as $v => $t)
                    <option value="{{ $v }}" @selected(old('waiting_on') === $v)>{{ $t }}</option>
                @endforeach
            </select>
            <input type="text" id="blocker" name="blocker" value="{{ old('blocker') }}" placeholder="Blocker, if any" class="{{ $input }}">
            <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="needs_help" value="1" @checked(old('needs_help'))> Needs help from the Head of Sales</label>
        </div>
    </div>

    <div class="{{ $row }}" x-show="! notInterested && ! removal">
        <label for="next_action_type" class="{{ $label }}">Next action <span class="text-danger ml-1">*</span></label>
        <div class="{{ $cell }}">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <select id="next_action_type" name="next_action_type" class="{{ $input }}">
                    <option value="">What next…</option>
                    @foreach (SalesPipeline::ACTION_TYPES as $v => $t)
                        <option value="{{ $v }}" @selected(old('next_action_type') === $v)>{{ $t }}</option>
                    @endforeach
                </select>
                <input type="date" id="next_action_due" name="next_action_due" value="{{ old('next_action_due') }}" min="{{ today()->addDay()->toDateString() }}" max="{{ today()->addDays(\App\Services\OpportunityService::NEXT_ACTION_WINDOW_DAYS)->toDateString() }}" class="{{ $input }}">
            </div>
            <input type="text" id="next_action_note" name="next_action_note" value="{{ old('next_action_note') }}" placeholder="e.g. Send the compliance pack to procurement" class="{{ $input }}">
            <p class="text-xs text-ink-faint">Required unless the opportunity is at Closing. The date must be after the report date, within {{ \App\Services\OpportunityService::NEXT_ACTION_WINDOW_DAYS }} days.</p>
            @error('next_action_type')<p class="text-xs text-danger">{{ $message }}</p>@enderror
            @error('next_action_due')<p class="text-xs text-danger">{{ $message }}</p>@enderror
        </div>
    </div>

    <div class="{{ $row }}">
        <span class="{{ $label }}">Outcome flags</span>
        <div class="{{ $cell }}">
            <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="not_interested" value="1" x-model="notInterested"> Client not interested (sends an account closing for approval)</label>
            <div x-show="notInterested" x-cloak class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <select id="not_interested_reason" name="not_interested_reason" class="field-control"><option value="">Reason…</option>@foreach (SalesPipeline::NOT_INTERESTED_REASONS as $v => $t)<option value="{{ $v }}" @selected(old('not_interested_reason') === $v)>{{ $t }}</option>@endforeach</select>
                <input type="date" id="revisit_date" name="revisit_date" value="{{ old('revisit_date') }}" min="{{ today()->addDay()->toDateString() }}" class="field-control" aria-label="Revisit date">
            </div>
            @error('not_interested_reason')<p class="text-xs text-danger">{{ $message }}</p>@enderror
            @error('revisit_date')<p class="text-xs text-danger">{{ $message }}</p>@enderror
            <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="propose_removal" value="1" x-model="removal"> Propose removing this account (sends a delete request for approval)</label>
            <input x-show="removal" x-cloak type="text" id="removal_reason" name="removal_reason" value="{{ old('removal_reason') }}" placeholder="Why should it be removed?" class="field-control">
            @error('removal_reason')<p class="text-xs text-danger">{{ $message }}</p>@enderror
            <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="flag_duplicate" value="1" @checked(old('flag_duplicate'))> Duplicate or needs another RM (flags it for the supervisor)</label>
            @error('type')<p class="text-xs text-danger">{{ $message }}</p>@enderror
        </div>
    </div>
</div>

{{-- Draft (2026-11-30): what the RM types is kept in this browser until the report is sent, so a dropped connection
     or a closed tab doesn't lose it. Restored only when the form comes back empty (not after a validation error). --}}
<p id="report-draft-note" class="hidden px-4 py-2 text-xs text-gold-700 bg-gold-50 border-b border-border">A draft of this report was restored from this device. <button type="button" id="report-draft-discard" class="underline">Discard it</button></p>
<script>
    (() => {
        const note = document.getElementById('report-draft-note');
        const form = note?.closest('form');
        if (! form) return;
        const key = 'wic-report-draft:' + @js(class_basename($client).':'.$client->id);
        const fresh = @js(! session()->hasOldInput());
        const fields = () => [...form.elements].filter((el) => el.name && el.type !== 'file' && el.name !== '_token' && el.type !== 'hidden');
        const read = () => { try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch (e) { return null; } };
        const save = () => {
            const data = {};
            fields().forEach((el) => {
                if (el.type === 'checkbox') { (data[el.name] ??= []); if (el.checked) data[el.name].push(el.value); }
                else if (el.type === 'radio') { if (el.checked) data[el.name] = el.value; }
                else data[el.name] = el.value;
            });
            try { localStorage.setItem(key, JSON.stringify(data)); } catch (e) {}
        };
        const draft = read();
        // After Alpine has drawn the form, so its bindings take the restored values instead of resetting them
        const restore = () => { if (fresh && draft) {
            fields().forEach((el) => {
                if (! (el.name in draft)) return;
                if (el.type === 'checkbox') el.checked = draft[el.name].includes(el.value);
                else if (el.type === 'radio') el.checked = draft[el.name] === el.value;
                else el.value = draft[el.name];
                el.dispatchEvent(new Event('input', { bubbles: true }));
                el.dispatchEvent(new Event('change', { bubbles: true }));
            });
            note.classList.remove('hidden');
        } };
        window.Alpine ? restore() : document.addEventListener('alpine:initialized', restore, { once: true });
        form.addEventListener('input', save);
        form.addEventListener('change', save);
        form.addEventListener('submit', () => { try { localStorage.removeItem(key); } catch (e) {} });
        document.getElementById('report-draft-discard')?.addEventListener('click', () => { try { localStorage.removeItem(key); } catch (e) {} location.reload(); });
    })();
</script>
