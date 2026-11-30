@use('App\Support\ExecutionPipeline')
@use('App\Support\SalesPipeline')
@use('App\Support\WasteCategories')
<x-layout :title="$jo->number">
    @php
        $p = $jo->progress();
        $requirement = ExecutionPipeline::EXIT_REQUIREMENTS[$jo->stage] ?? null;
        $next = ExecutionPipeline::next($jo->lot, $jo->stage);
        $full = fn (int $m) => 'KES '.number_format($m / 100);
    @endphp
    <x-page-header :title="$jo->number.' · '.($client?->name ?? 'Client')" :subtitle="SalesPipeline::LOTS[$jo->lot].' · '.$jo->statusLabel().' · '.($jo->executionManager?->name ?? 'unassigned')" :back="route('execution.index')" back-label="Back to execution" />

    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm">
        <ol class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-4 gap-2" aria-label="Execution stages">
            @foreach (ExecutionPipeline::STAGES[$jo->lot] as $key => $label)
                @php $n = ExecutionPipeline::number($jo->lot, $key); $at = ExecutionPipeline::number($jo->lot, $jo->stage); @endphp
                <li @class(['rounded-lg border px-3 py-2 text-sm', 'border-brand-600 bg-brand-50 font-semibold text-brand-800' => $key === $jo->stage, 'border-border text-ink' => $n < $at, 'border-border text-ink-faint' => $n > $at])><span class="block text-xs uppercase tracking-wide">{{ $n }}</span>{{ $label }}</li>
            @endforeach
        </ol>
        <dl class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
            <div><dt class="text-ink-faint">Progress</dt><dd class="tabular-nums">{{ $p['done'] }} of {{ $p['total'] }} stages · {{ $jo->daysInStage() }}d in stage @if ($jo->isStalled())<span class="block text-xs font-medium text-red-700">Stalled</span>@endif</dd></div>
            <div><dt class="text-ink-faint">Collections</dt><dd class="tabular-nums">{{ $jo->collections->count() }}{{ $jo->planned_collections ? ' of '.$jo->planned_collections.' planned' : '' }} · {{ rtrim(rtrim(number_format((float) $jo->collections->sum('quantity'), 2), '0'), '.') }} {{ $jo->unit }}{{ $jo->quantity ? ' of '.rtrim(rtrim(number_format((float) $jo->quantity, 2), '0'), '.') : '' }}</dd></div>
            <div><dt class="text-ink-faint">Value</dt><dd class="tabular-nums">{{ $jo->value_minor ? $full($jo->value_minor) : ($jo->lot === 1 ? 'Set by the auction' : '—') }}</dd></div>
            <div><dt class="text-ink-faint">Order</dt><dd>{{ $jo->lso?->reference_number ?? $jo->serviceOrder?->reference_number ?? 'Not registered' }}</dd></div>
            <div><dt class="text-ink-faint">Reference</dt><dd>{{ $jo->reference }} {{ $jo->reference_date?->format('d M Y') }}</dd></div>
            <div><dt class="text-ink-faint">Start</dt><dd>{{ $jo->start_date?->format('d M Y') ?? '—' }}</dd></div>
            <div><dt class="text-ink-faint">Location</dt><dd>{{ $jo->location }}</dd></div>
            <div><dt class="text-ink-faint">Site contact</dt><dd>{{ $jo->site_contact }}</dd></div>
            <div style="grid-column: 1 / -1"><dt class="text-ink-faint">Items</dt><dd class="whitespace-pre-line">{{ $jo->items }}@if ($jo->hazardous) <span class="rounded-full px-2 py-0.5 bg-red-50 text-red-700 text-xs">Hazardous</span>@endif</dd></div>
            @if ($jo->special_requirements)<div style="grid-column: 1 / -1"><dt class="text-ink-faint">Special requirements</dt><dd>{{ $jo->special_requirements }}</dd></div>@endif
            <div class="text-xs text-ink-faint" style="grid-column: 1 / -1">From sales: {{ $jo->rm?->name ?? '—' }} @if ($jo->opportunity) · <a href="{{ route('pipeline.show', $jo->opportunity) }}" class="text-brand-700 hover:underline">opportunity</a>@endif @if ($jo->salesRequest) · <a href="{{ route('approvals.show', $jo->salesRequest) }}" class="text-brand-700 hover:underline">job order form</a>@endif</div>
        </dl>
    </section>

    @if ($jo->parent_id || $jo->runs->isNotEmpty() || ($canUpdate && $jo->status === 'completed'))
        <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-center justify-between gap-3 text-sm">
            <span>Run {{ $jo->run }}@if ($jo->parent) of <a href="{{ route('execution.show', $jo->parent) }}" class="text-brand-700 hover:underline">{{ $jo->parent->number }}</a>@endif
                @foreach (($jo->parent ?? $jo)->runs as $r)@if ($r->id !== $jo->id) · <a href="{{ route('execution.show', $r) }}" class="text-brand-700 hover:underline">run {{ $r->run }}</a>@endif @endforeach
                @if ($jo->frequency)<span class="text-ink-faint">· {{ $jo->frequency }}</span>@endif</span>
            @if ($canUpdate && $jo->status === 'completed')
                <form method="POST" action="{{ route('execution.next-run', $jo) }}">@csrf<button class="btn btn-secondary">Start the next run</button></form>
            @endif
        </section>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        @if ($canAssign && ! $jo->isAccepted() && $jo->isOpen())
            <form method="POST" action="{{ route('execution.accept', $jo) }}" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
                @csrf
                <div class="flex-1"><label for="accept_manager" class="field-label">Accept and send to</label><select id="accept_manager" name="execution_manager_id" class="field-control">@foreach ($managers as $m)<option value="{{ $m->id }}" @selected($jo->execution_manager_id === $m->id)>{{ $m->name }}{{ $jo->execution_manager_id === $m->id ? ' (proposed)' : '' }}</option>@endforeach</select></div>
                <button class="btn btn-primary">Accept</button>
            </form>
        @elseif (! $jo->isAccepted())
            <p class="text-sm text-ink-muted">Waiting for the Head of Operations to accept{{ $jo->executionManager ? ' (proposed: '.$jo->executionManager->name.')' : '' }}.</p>
        @endif
        @if ($canAssign && $jo->isAccepted())
            <form method="POST" action="{{ route('execution.assign', $jo) }}" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
                @csrf
                <div class="flex-1"><label for="execution_manager_id" class="field-label">Execution Manager</label><select id="execution_manager_id" name="execution_manager_id" class="field-control">@foreach ($managers as $m)<option value="{{ $m->id }}" @selected($jo->execution_manager_id === $m->id)>{{ $m->name }}</option>@endforeach</select></div>
                <button class="btn btn-secondary">Reassign</button>
            </form>
        @endif

        @if ($canUpdate && $jo->status === 'in_progress' && $next)
            <form method="POST" action="{{ route('execution.advance', $jo) }}" enctype="multipart/form-data" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-col gap-3">
                @csrf
                <h2 class="font-medium text-ink">Next: {{ ExecutionPipeline::label($jo->lot, $next) }}</h2>
                @if ($requirement)<p class="text-xs text-ink-faint">{{ ExecutionPipeline::REQUIREMENT_LABELS[$requirement] }}</p>@endif
                <textarea name="note" rows="2" class="field-control" placeholder="Note" aria-label="Note"></textarea>
                @if ($requirement === 'document')<input type="file" name="document" class="text-sm" aria-label="Stage document">@endif
                <button class="btn btn-primary self-start">{{ $next === ExecutionPipeline::FINANCE_HANDOFF ? 'Hand over to Finance' : 'Move on' }}</button>
            </form>
        @endif

        @if ($canUpdate && ! $jo->lso_id && ! $jo->service_order_id && $jo->isOpen())
            <form method="POST" action="{{ route('execution.register-order', $jo) }}" enctype="multipart/form-data" class="bg-panel border border-border rounded-xl p-5 shadow-sm grid grid-cols-1 sm:grid-cols-2 gap-3">
                @csrf
                <h2 class="sm:col-span-2 font-medium text-ink">Register the {{ $jo->lot === 1 ? 'LSO (value 0 until the auction)' : 'service order' }}</h2>
                <input type="text" name="reference" required value="{{ $jo->reference }}" class="field-control" aria-label="Reference">
                <input type="date" name="order_date" required max="{{ today()->toDateString() }}" value="{{ $jo->reference_date?->toDateString() }}" class="field-control" aria-label="Order date">
                @if ($jo->lot === 2)<input type="number" name="amount" min="1" value="{{ $jo->value_minor ? $jo->value_minor / 100 : '' }}" class="field-control" placeholder="Amount (KES)" aria-label="Amount">@endif
                <input type="file" name="document" class="text-sm" aria-label="Order document">
                <button class="btn btn-secondary sm:col-span-2">Register</button>
            </form>
        @endif

        @if ($canUpdate && $jo->lot === 1 && $jo->lso && $jo->isOpen())
            <form method="POST" action="{{ route('execution.auction-value', $jo) }}" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
                @csrf
                <div class="flex-1"><label for="value" class="field-label">Value reached at the auction (KES)</label><input type="number" id="value" name="value" min="1" required value="{{ $jo->value_minor ? $jo->value_minor / 100 : '' }}" class="field-control"></div>
                <button class="btn btn-secondary">Save value</button>
            </form>
        @endif

        @if ($canUpdate && $jo->isOpen())
            <form method="POST" action="{{ route('execution.status', $jo) }}" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-col gap-3">
                @csrf
                <h2 class="font-medium text-ink">Exception</h2>
                <select name="status" class="field-control" aria-label="Status">
                    @if ($jo->status === 'on_hold')<option value="in_progress">Resume</option>@else<option value="on_hold">Put on hold</option>@endif
                    <option value="returned_to_sales">Return to Sales</option>
                </select>
                <input type="text" name="reason" required minlength="5" class="field-control" placeholder="Reason" aria-label="Reason">
                <button class="btn btn-secondary self-start">Save</button>
            </form>
        @endif
    </div>

    @if ($canUpdate && $jo->isOpen())
        <form method="POST" action="{{ route('execution.collections.store', $jo) }}" class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm"
            x-data="{ categories: @js($categories), category: '', sub: '', get subs() { return this.categories[this.category]?.subcategories ?? {} }, get units() { return this.category ? (this.subs[this.sub]?.units ?? this.categories[this.category]?.units ?? []) : [] } }">
            @csrf
            <h2 class="font-medium text-ink">Record a collection</h2>
            <p class="text-xs text-ink-faint">Credited to {{ $jo->rm?->name ?? 'the RM' }}; recorded by you. @if ($jo->lot === 2) Priced at the contract rate; Finance confirms the revenue.@endif</p>
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-3 gap-3">
                <select name="category" x-model="category" required class="field-control" aria-label="Category"><option value="">Category…</option><template x-for="(c, key) in categories" :key="key"><option :value="key" x-text="c.label"></option></template></select>
                @if (WasteCategories::hasSubcategories($lot))
                    <select name="subcategory" x-model="sub" class="field-control" aria-label="Subcategory"><option value="">Subcategory…</option><template x-for="(s, key) in subs" :key="key"><option :value="key" x-text="s.label"></option></template></select>
                @endif
                <select name="unit" required class="field-control" aria-label="Unit"><option value="">Unit…</option><template x-for="u in units" :key="u"><option :value="u" x-text="u"></option></template></select>
                <input type="number" name="quantity" step="0.01" min="0.01" required class="field-control" placeholder="Quantity" aria-label="Quantity">
                <input type="date" name="collection_date" required max="{{ today()->toDateString() }}" value="{{ today()->toDateString() }}" class="field-control" aria-label="Collection date">
                <input type="text" name="contact_person_name" required class="field-control" placeholder="Client contact at collection" aria-label="Contact name">
                <input type="text" name="contact_person_number" required class="field-control" placeholder="Contact phone" aria-label="Contact phone">
                <input type="text" name="description" class="field-control sm:col-span-2" placeholder="Description (optional)" aria-label="Description">
            </div>
            <button class="mt-3 btn btn-primary">Record collection</button>
        </form>
    @endif

    @if ($jo->isOpen() && (auth()->user()->isAdmin() || $jo->rm_id === auth()->id() || $canAssign || $jo->execution_manager_id === auth()->id()))
        <form method="POST" action="{{ route('execution.cancel', $jo) }}" class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
            @csrf
            <div class="flex-1 min-w-0"><label for="cancel_reason" class="field-label">Cancel this job order (goes to the supervisor and the Head of Sales for approval)</label><input type="text" id="cancel_reason" name="reason" required minlength="10" class="field-control" placeholder="Why should it be cancelled?"></div>
            <button class="btn btn-secondary">Request cancellation</button>
        </form>
    @endif

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Collections</h2>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($jo->collections->sortByDesc('collection_date') as $c)
                    <li class="py-2">{{ $c->collection_date?->format('d M Y') }} · {{ WasteCategories::categoryLabel($c->lot, $c->category) }} · {{ $c->quantity }} {{ $c->unit }} · by {{ $c->collected_by }}
                        @if ($c->lsoLot)<span class="block text-xs text-ink-faint">Finance: {{ $c->lsoLot->status ?? 'pending' }}</span>@endif</li>
                @empty
                    <li class="py-2 text-ink-muted">No collections yet.</li>
                @endforelse
            </ul>
        </section>
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">History</h2>
            <ol class="mt-3 divide-y divide-border text-sm">
                @foreach ($jo->history->reverse() as $h)
                    <li class="py-2"><span class="font-medium">{{ ExecutionPipeline::label($jo->lot, $h->to_stage) }}</span> · {{ ExecutionPipeline::STATUSES[$h->to_status] ?? $h->to_status }}
                        <span class="block text-xs text-ink-faint">{{ $h->created_at?->format('d M Y H:i') }} · {{ $h->user?->name ?? 'System' }}</span>
                        @if ($h->note)<span class="block text-ink-muted">{{ $h->note }}</span>@endif
                        @if ($h->document_path)<a href="{{ route('execution.document', $h) }}" class="text-xs text-brand-700 hover:underline">{{ $h->document_original_filename }}</a>@endif
                    </li>
                @endforeach
            </ol>
        </section>
    </div>
</x-layout>
