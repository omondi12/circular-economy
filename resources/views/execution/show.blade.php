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
    <x-page-header :title="$jo->number.' · '.($client?->name ?? 'Client')" :subtitle="SalesPipeline::LOTS[$jo->lot].' · '.$jo->statusLabel().' · '.$jo->holderLabel()" :back="route('execution.index')" back-label="Back to execution" />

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
            @php $salesFiles = $jo->salesRequest?->data ?? []; @endphp
            @if (! empty($salesFiles['attachments']) || ! empty($salesFiles['lso_document']))
                <div style="grid-column: 1 / -1"><dt class="text-ink-faint">Documents from sales</dt><dd class="flex flex-wrap gap-3">
                    @if (! empty($salesFiles['lso_document']))<a href="{{ route('approvals.lso-document', $jo->salesRequest) }}" class="text-brand-700 hover:underline">LSO: {{ $salesFiles['lso_document']['name'] }}</a>@endif
                    @foreach ($salesFiles['attachments'] ?? [] as $i => $file)<a href="{{ route('approvals.attachment', [$jo->salesRequest, $i]) }}" class="text-brand-700 hover:underline">{{ $file['name'] }}</a>@endforeach
                </dd></div>
            @endif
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

    {{-- Execution plan (2026-12-03, the boss): made by the Execution Manager, reviewed by the Head of Execution; its dates are the SLA --}}
    @php
        $plan = $jo->executionPlan;
        $sla = $jo->slaDates();
        $planTone = ['submitted' => 'bg-gold-50 text-gold-700', 'approved' => 'bg-brand-50 text-brand-800', 'returned' => 'bg-red-50 text-red-700'];
        $milestoneRows = collect($plan?->milestones ?? [])->pad(\App\Models\ExecutionPlan::MAX_MILESTONES, ['title' => '', 'due_date' => null]);
    @endphp
    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="plan-title">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h2 id="plan-title" class="font-medium text-ink">Execution plan</h2>
            @if ($plan)
                <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $planTone[$plan->status] ?? '' }}">{{ $plan->statusLabel() }}</span>
            @endif
        </div>

        @if ($plan)
            <dl class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                <div><dt class="text-ink-faint">Client</dt><dd>{{ $client?->name ?? '—' }}</dd></div>
                <div><dt class="text-ink-faint">Start</dt><dd>{{ $plan->start_date->format('d M Y') }}</dd></div>
                <div><dt class="text-ink-faint">End</dt><dd>{{ $plan->end_date->format('d M Y') }}</dd></div>
                <div><dt class="text-ink-faint">SLA</dt><dd>
                    @if (! $jo->isOpen())
                        {{ $jo->statusLabel() }}
                    @elseif ($jo->slaBreached())
                        <span class="font-medium text-red-700">Breached</span>
                    @elseif ($plan->start_date->isFuture())
                        Starts in {{ (int) today()->diffInDays($plan->start_date) }} day(s)
                    @else
                        {{ (int) today()->diffInDays($plan->end_date) }} day(s) left
                    @endif
                </dd></div>
                <div style="grid-column: 1 / -1"><dt class="text-ink-faint">Collaboration by</dt><dd>{{ $plan->collaborators ?? '—' }}</dd></div>
                @if ($plan->notes)<div style="grid-column: 1 / -1"><dt class="text-ink-faint">Notes</dt><dd class="whitespace-pre-line">{{ $plan->notes }}</dd></div>@endif
                @if ($plan->milestones)
                    <div style="grid-column: 1 / -1"><dt class="text-ink-faint">Milestones</dt><dd>
                        <ol class="mt-1 divide-y divide-border">
                            @foreach ($plan->milestones as $i => $m)
                                <li class="py-1 flex justify-between gap-3"><span>{{ $i + 1 }}. {{ $m['title'] }}</span>@if ($m['due_date'])<span @class(['tabular-nums whitespace-nowrap', 'text-red-700' => $jo->isOpen() && \Illuminate\Support\Carbon::parse($m['due_date'])->lt(today())])>{{ \Illuminate\Support\Carbon::parse($m['due_date'])->format('d M Y') }}</span>@endif</li>
                            @endforeach
                        </ol>
                    </dd></div>
                @endif
                <div class="text-xs text-ink-faint" style="grid-column: 1 / -1">
                    Sent by {{ $plan->submitter?->name ?? '—' }} on {{ $plan->submitted_at->format('d M Y H:i') }}@if ($plan->reviewed_at) · {{ $plan->status === 'approved' ? 'Approved' : 'Returned' }} by {{ $plan->reviewer?->name ?? '—' }} on {{ $plan->reviewed_at->format('d M Y H:i') }}@endif
                </div>
                @if ($plan->review_comment)<div style="grid-column: 1 / -1" class="rounded-lg bg-gold-50 px-3 py-2"><dt class="text-ink-faint">Head of Execution</dt><dd class="whitespace-pre-line">{{ $plan->review_comment }}</dd></div>@endif
            </dl>

            @if ($canApprove && $plan->isPending())
                <form method="POST" action="{{ route('execution.plan.review', $plan) }}" class="mt-4 flex flex-wrap items-end gap-3">
                    @csrf
                    <div class="flex-1"><label for="plan_comment" class="field-label">Comment (needed to return it)</label><input type="text" id="plan_comment" name="comment" maxlength="2000" class="field-control"></div>
                    <button name="action" value="approve" class="btn btn-primary">Approve</button>
                    <button name="action" value="return" class="btn btn-secondary">Return for changes</button>
                </form>
            @endif
        @else
            <p class="mt-2 text-sm text-ink-muted">No plan yet.{{ $sla['start'] ? ' Until there is one, the SLA is the required start date ('.$sla['start']->format('d M Y').').' : '' }}</p>
        @endif

        @if ($canUpdate && $jo->isOpen())
            <details class="mt-4" @if (! $plan || $plan->status === 'returned') open @endif>
                <summary class="cursor-pointer text-sm font-medium text-brand-700">{{ $plan ? 'Change the plan' : 'Make the execution plan' }}</summary>
                <form method="POST" action="{{ route('execution.plan.save', $jo) }}" class="mt-3 flex flex-col gap-3">
                    @csrf
                    <div><span class="field-label">Client</span><p class="text-sm">{{ $client?->name ?? '—' }}</p></div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div><label for="plan_start" class="field-label">Start date</label><input type="date" id="plan_start" name="start_date" required value="{{ old('start_date', $plan?->start_date?->toDateString() ?? $jo->start_date?->toDateString()) }}" class="field-control"></div>
                        <div><label for="plan_end" class="field-label">End date</label><input type="date" id="plan_end" name="end_date" required value="{{ old('end_date', $plan?->end_date?->toDateString()) }}" class="field-control"></div>
                    </div>
                    <div><label for="plan_collaborators" class="field-label">Collaboration by <span class="text-ink-faint">(who will help you)</span></label><input type="text" id="plan_collaborators" name="collaborators" maxlength="500" value="{{ old('collaborators', $plan?->collaborators) }}" class="field-control" placeholder="Name(s)"></div>
                    <div><label for="plan_notes" class="field-label">Notes</label><textarea id="plan_notes" name="notes" rows="3" maxlength="5000" class="field-control">{{ old('notes', $plan?->notes) }}</textarea></div>
                    @php
                        $filledMilestones = collect(old('milestones', $plan?->milestones ?? []))->filter(fn ($m) => filled($m['title'] ?? null))->keys()->max();
                        $shownMilestones = min(\App\Models\ExecutionPlan::MAX_MILESTONES, max(3, $filledMilestones === null ? 0 : $filledMilestones + 2));
                    @endphp
                    <fieldset class="flex flex-col gap-2" x-data="{ shown: {{ $shownMilestones }} }">
                        <legend class="field-label">Milestones <span class="text-ink-faint">(optional, up to {{ \App\Models\ExecutionPlan::MAX_MILESTONES }})</span></legend>
                        @foreach ($milestoneRows as $i => $m)
                            <div class="flex flex-wrap gap-2" x-show="shown > {{ $i }}" @if ($i >= $shownMilestones) x-cloak @endif>
                                <input type="text" name="milestones[{{ $i }}][title]" maxlength="255" value="{{ old('milestones.'.$i.'.title', $m['title']) }}" class="field-control flex-1" placeholder="Milestone {{ $i + 1 }}" aria-label="Milestone {{ $i + 1 }}">
                                <input type="date" name="milestones[{{ $i }}][due_date]" value="{{ old('milestones.'.$i.'.due_date', $m['due_date']) }}" class="field-control" aria-label="Milestone {{ $i + 1 }} date">
                            </div>
                        @endforeach
                        <button type="button" class="btn btn-secondary btn-sm self-start" x-show="shown < {{ \App\Models\ExecutionPlan::MAX_MILESTONES }}" x-on:click="shown++">Add another milestone</button>
                    </fieldset>
                    @if ($errors->hasAny(['start_date', 'end_date', 'collaborators', 'notes', 'milestones']))
                        <p class="text-sm text-red-700">{{ $errors->first('start_date') ?: $errors->first('end_date') ?: $errors->first('collaborators') ?: $errors->first('notes') ?: $errors->first('milestones') }}</p>
                    @endif
                    <button class="btn btn-primary self-start">Save and send to the Head of Execution</button>
                </form>
            </details>
        @endif
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        @if ($canApprove && ! $jo->isExecutionApproved() && ! $jo->isAccepted() && $jo->isOpen())
            <div class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-col gap-3" x-data="{ rejecting: false }">
                <h2 class="font-medium text-ink">Waiting for your approval</h2>
                <div class="flex flex-wrap gap-2">
                    <form method="POST" action="{{ route('execution.approve', $jo) }}">@csrf<button class="btn btn-primary">Approve for execution</button></form>
                    <button type="button" class="btn btn-secondary" x-on:click="rejecting = ! rejecting" x-bind:aria-expanded="rejecting">Reject</button>
                </div>
                <form method="POST" action="{{ route('execution.reject', $jo) }}" x-show="rejecting" x-cloak class="flex flex-col gap-2">
                    @csrf
                    <label for="reject_reason" class="field-label">Why is it rejected?</label>
                    <input id="reject_reason" name="reason" required minlength="5" maxlength="1000" class="field-control" placeholder="The Head of Sales sees this">
                    <button class="btn btn-danger self-start">Reject and send back</button>
                </form>
            </div>
        @elseif ($canAssign && $jo->isExecutionApproved() && ! $jo->isAccepted() && $jo->isOpen())
            <form method="POST" action="{{ route('execution.accept', $jo) }}" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-wrap items-end gap-3">
                @csrf
                <div class="flex-1"><label for="accept_manager" class="field-label">Approved by {{ $jo->executionApprover?->name ?? 'the Head of Execution' }}. Assign to</label><select id="accept_manager" name="execution_manager_id" class="field-control">@foreach ($managers as $m)<option value="{{ $m->id }}" @selected($jo->execution_manager_id === $m->id)>{{ $m->name }}{{ $jo->execution_manager_id === $m->id ? ' (proposed)' : '' }}</option>@endforeach</select></div>
                <button class="btn btn-primary">Assign</button>
            </form>
        @elseif (! $jo->isAccepted() && $jo->isOpen())
            <p class="text-sm text-ink-muted">{{ $jo->isExecutionApproved() ? 'Approved by '.($jo->executionApprover?->name ?? 'the Head of Execution').'. Waiting for the Execution Admin to assign it' : 'Waiting for the Head of Execution to approve' }}{{ $jo->isExecutionApproved() && $jo->executionManager ? ' (proposed: '.$jo->executionManager->name.')' : '' }}.</p>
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
