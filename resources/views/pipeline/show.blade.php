@use('App\Support\SalesPipeline')
<x-layout :title="$client?->name ?? 'Opportunity'">
    @php
        $o = $opportunity;
        $next = SalesPipeline::nextStage($o->stage);
        $prefix = auth()->user()->isSupervisor() ? 'supervisor' : 'rm';
        $reportRoute = match (true) {
            $client instanceof \App\Models\StateCorporation && (auth()->user()->isRm() || auth()->user()->isSupervisor()) => route($prefix.'.clients.reports.index', $client),
            $client instanceof \App\Models\StateCorporation && auth()->user()->canAccessAdminArea() => route('admin.clients.reports.index', $client),
            $client instanceof \App\Models\GovernmentEntity && ($client->assigned_rm_id === auth()->id() || auth()->user()->isAdmin()) => route($prefix.'.entities.reports.index', $client),
            default => null,
        };
    @endphp

    <x-page-header :title="$client?->name ?? 'Client removed'" :subtitle="SalesPipeline::LOTS[$o->lot].' · '.($owner?->name ?? 'No RM').($owner?->supervisor ? ' · supervisor '.$owner->supervisor->name : '')" :back="route('pipeline.index')" back-label="Back to the pipeline">
        <x-slot:actions>
            @if ($reportRoute && $canManage)<a href="{{ $reportRoute }}" class="btn btn-primary">Log a report</a>@endif
        </x-slot:actions>
    </x-page-header>

    {{-- Where it stands --}}
    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            @if ($o->outcome)
                <span class="rounded-full px-3 py-1 font-medium {{ $o->outcome === 'won' ? 'bg-brand-50 text-brand-800' : 'bg-red-50 text-red-700' }}">{{ SalesPipeline::OUTCOMES[$o->outcome] }}</span>
                @if ($o->outcome_reason)<span class="text-ink-muted">{{ $o->outcome_reason }}</span>@endif
                @if ($o->revisit_date)<span class="text-ink-muted">· revisit {{ $o->revisit_date->format('d M Y') }}</span>@endif
            @else
                <span class="rounded-full px-3 py-1 font-medium bg-brand-50 text-brand-800">{{ SalesPipeline::STATUSES[$o->status] }}</span>
                <span class="text-ink-muted">{{ $o->daysInStage() }} day(s) in {{ $o->stageLabel() }}</span>
                @if ($o->isStale())<span class="rounded-full px-2 py-0.5 bg-red-50 text-red-700 text-xs">Stale: no activity in {{ SalesPipeline::STALE_DAYS }}+ days</span>@endif
                @if ($o->go_no_go)<span class="rounded-full px-2 py-0.5 bg-gold-100 text-gold-700 text-xs">Go/No-Go: {{ ['pending' => 'pending', 'go' => 'Go', 'no_go' => 'No-Go'][$o->go_no_go] }}</span>@endif
                @if ($o->review_stage)<span class="rounded-full px-2 py-0.5 bg-gold-100 text-gold-700 text-xs">Check this stage (migrated from "{{ $o->legacy_stage }}")</span>@endif
                @if ($o->migrated_stage_confidence === 'low')<span class="rounded-full px-2 py-0.5 bg-gold-100 text-gold-700 text-xs">Stage not confirmed yet</span>@endif
            @endif
        </div>
        <ol class="mt-4 grid grid-cols-2 sm:grid-cols-3 gap-2" aria-label="Sales stages">
            @foreach (SalesPipeline::STAGES as $key => $label)
                @php $i = SalesPipeline::stageIndex($key); $at = SalesPipeline::stageIndex($o->stage); @endphp
                <li @class(['rounded-lg border px-3 py-2 text-sm', 'border-brand-600 bg-brand-50 font-semibold text-brand-800' => $key === $o->stage, 'border-border text-ink' => $i < $at && $key !== $o->stage, 'border-border text-ink-faint' => $i > $at])>
                    <span class="block text-xs uppercase tracking-wide">Stage {{ $i + 1 }}</span>{{ $label }}
                </li>
            @endforeach
        </ol>
        <dl class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
            <div><dt class="text-ink-faint">Estimated value</dt><dd class="tabular-nums">{{ $o->estimated_value_minor ? 'KES '.number_format($o->estimated_value_minor / 100) : '—' }}</dd></div>
            <div><dt class="text-ink-faint">Expected decision</dt><dd>{{ $o->expected_close_date?->format('d M Y') ?? '—' }}</dd></div>
            <div><dt class="text-ink-faint">Last activity</dt><dd>{{ $o->last_activity_at?->format('d M Y') ?? '—' }}</dd></div>
            <div><dt class="text-ink-faint">Owner</dt><dd>{{ $owner?->name ?? 'No RM' }}@if ($o->needsReassignment())<span class="block text-xs text-red-700">Needs reassignment</span>@endif</dd></div>
        </dl>
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
        {{-- Change stage --}}
        @if ($canManage && $o->isOpen())
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm" x-data="{ to: '{{ $next }}' }">
                <h2 class="font-medium text-ink">Change stage</h2>
                <form method="POST" action="{{ route('pipeline.move', $o) }}" class="mt-3 flex flex-col gap-3">
                    @csrf
                    <div><label for="to_stage" class="field-label">Move to</label>
                        <select id="to_stage" name="stage" x-model="to" class="field-control">
                            @foreach (SalesPipeline::STAGES as $key => $label)
                                @continue($key === $o->stage)
                                <option value="{{ $key }}">{{ SalesPipeline::stageIndex($key) + 1 }} · {{ $label }}{{ SalesPipeline::stageIndex($key) < SalesPipeline::stageIndex($o->stage) ? ' (back)' : '' }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if (SalesPipeline::EXIT_CRITERIA[$o->stage] !== [])
                        <fieldset x-show="to === '{{ $next }}'" class="flex flex-col gap-1 text-sm">
                            <legend class="field-label">To leave {{ $o->stageLabel() }}, confirm:</legend>
                            @foreach (SalesPipeline::EXIT_CRITERIA[$o->stage] as $criterion)
                                <label class="inline-flex items-start gap-2"><input type="checkbox" name="criteria[]" value="{{ $criterion }}" class="mt-1"> {{ $criterion }}</label>
                            @endforeach
                        </fieldset>
                    @endif
                    <div><label for="note" class="field-label">Note (why; a reason when moving back)</label><textarea id="note" name="note" rows="2" required minlength="5" class="field-control"></textarea></div>
                    @if ($canOverride)
                        <label class="inline-flex items-center gap-2 text-sm"><input type="checkbox" name="override" value="1"> Override the stage order (logged)</label>
                    @endif
                    <button class="btn btn-primary self-start">Move</button>
                    @if ($o->stage === SalesPipeline::CLOSING)<p class="text-xs text-ink-faint">At Closing, send the Job Order Form or the Account Closing Form below. Won comes only from an approved job order.</p>@endif
                </form>

                @if ($canOverride && $o->stage === SalesPipeline::PROPOSAL)
                    <form method="POST" action="{{ route('pipeline.go-no-go', $o) }}" class="mt-5 border-t border-border pt-3 flex flex-col gap-2">
                        @csrf
                        <h3 class="text-sm font-medium text-ink">Go / No-Go</h3>
                        <textarea name="note" rows="2" required minlength="5" class="field-control" placeholder="Reason for the decision" aria-label="Reason for the decision"></textarea>
                        <div class="flex gap-2"><button name="decision" value="go" class="btn btn-primary">Go</button><button name="decision" value="no_go" class="btn btn-secondary">No-Go (closes as lost)</button></div>
                    </form>
                @endif
            </section>
        @endif

        {{-- Next actions --}}
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Next actions</h2>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($o->nextActions->sortBy([['status', 'desc'], ['due_date', 'asc']]) as $action)
                    <li class="py-2 flex flex-wrap items-center justify-between gap-2">
                        <span>
                            <span class="font-medium">{{ SalesPipeline::ACTION_TYPES[$action->type] }}</span> · {{ $action->due_date->format('d M Y') }} · {{ $action->owner?->name }}
                            @if ($action->note)<span class="block text-ink-muted">{{ $action->note }}</span>@endif
                        </span>
                        @if ($action->status === 'open')
                            <span class="flex items-center gap-2">
                                @if ($action->isOverdue())<span class="text-xs font-medium text-red-700">Overdue</span>@endif
                                @if ($canManage)<form method="POST" action="{{ route('next-actions.done', $action) }}">@csrf<button class="text-xs text-brand-700 hover:underline">Done</button></form>@endif
                            </span>
                        @else
                            <span class="text-xs text-ink-faint">{{ ucfirst($action->status) }}</span>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-ink-muted">No next action yet.</li>
                @endforelse
            </ul>
            @if ($canManage && $o->isOpen())
                <form method="POST" action="{{ route('pipeline.next-actions.store', $o) }}" class="mt-3 grid grid-cols-1 sm:grid-cols-3 gap-2">
                    @csrf
                    <select name="next_action_type" required class="field-control" aria-label="Action"><option value="">Action…</option>@foreach (SalesPipeline::ACTION_TYPES as $v => $t)<option value="{{ $v }}">{{ $t }}</option>@endforeach</select>
                    <input type="date" name="next_action_due" required min="{{ today()->addDay()->toDateString() }}" max="{{ today()->addDays(\App\Services\OpportunityService::NEXT_ACTION_WINDOW_DAYS)->toDateString() }}" class="field-control" aria-label="Due date">
                    <input type="text" name="next_action_note" class="field-control" placeholder="Note" aria-label="Note">
                    <button class="btn btn-secondary sm:col-span-3">Add next action</button>
                </form>
            @endif
        </section>
    </div>

    {{-- Forms that go for approval, and what came of them --}}
    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="font-medium text-ink">Job order, closing and delete requests</h2>
            @if ($isOwner && $client && ! $client->trashed())
                <div class="flex flex-wrap gap-2">
                    @if ($o->isOpen() && $o->stage === SalesPipeline::CLOSING)<a href="{{ route('approvals.create', ['type' => 'job_order', 'opportunity' => $o->id]) }}" class="btn btn-primary">Job Order Form</a>@endif
                    @if ($o->isOpen())<a href="{{ route('approvals.create', ['type' => 'closing', 'opportunity' => $o->id]) }}" class="btn btn-secondary">Account Closing Form</a>@endif
                    <a href="{{ route('approvals.create', ['type' => 'delete', 'opportunity' => $o->id]) }}" class="btn btn-secondary">Request deletion</a>
                </div>
            @endif
        </div>
        <ul class="mt-3 divide-y divide-border text-sm">
            @forelse ($requests as $r)
                <li class="py-2"><a href="{{ route('approvals.show', $r) }}" class="text-brand-700 hover:underline">{{ \App\Models\SalesRequest::TYPES[$r->type] }}</a> · {{ \App\Models\SalesRequest::STATUSES[$r->status] }} · {{ $r->created_at->format('d M Y') }}</li>
            @empty
                <li class="py-2 text-ink-muted">None yet.</li>
            @endforelse
        </ul>
        @if ($jobOrders->isNotEmpty())
            <h3 class="mt-4 text-sm font-medium text-ink">In execution (read only)</h3>
            <ul class="mt-2 divide-y divide-border text-sm">
                @foreach ($jobOrders as $jo)
                    <li class="py-2"><a href="{{ route('execution.show', $jo) }}" class="text-brand-700 hover:underline">{{ $jo->number }}</a> · {{ $jo->stageLabel() }} · {{ $jo->statusLabel() }} · {{ $jo->progress()['done'] }}/{{ $jo->progress()['total'] }} stages</li>
                @endforeach
            </ul>
        @endif
        @if ($o->lsos->isNotEmpty() || $o->serviceOrders->isNotEmpty())
            <p class="mt-3 text-sm text-ink-muted">Orders: {{ $o->lsos->pluck('reference_number')->merge($o->serviceOrders->pluck('reference_number'))->join(', ') }}</p>
        @endif
    </section>

    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Reports</h2>
            <ul class="mt-3 divide-y divide-border text-sm">
                @forelse ($reports as $report)
                    <li class="py-3">
                        <span class="font-medium">{{ $report->report_date->format('d M Y') }}</span> · {{ $report->engagement_type }} · {{ $report->rm?->name }}
                        @if ($report->activity_outcome)<span class="text-ink-muted">· {{ SalesPipeline::ACTIVITY_OUTCOMES[$report->activity_outcome] ?? $report->activity_outcome }}</span>@endif
                        <span class="block text-ink-muted">{{ $report->outcome }}</span>
                        @foreach ($report->reviewComments as $comment)
                            <span class="mt-1 block rounded-lg bg-gold-50 px-3 py-2 text-xs"><span class="font-medium">{{ $comment->user?->name }}:</span> {{ $comment->body }} @if ($comment->acknowledged_at)<span class="text-ink-faint">· seen</span>@endif</span>
                        @endforeach
                    </li>
                @empty
                    <li class="py-2 text-ink-muted">No reports on this opportunity yet.</li>
                @endforelse
            </ul>
        </section>

        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
            <h2 class="font-medium text-ink">Stage history</h2>
            <ol class="mt-3 divide-y divide-border text-sm">
                @foreach ($o->history->reverse() as $h)
                    <li class="py-2">
                        <span class="font-medium">{{ SalesPipeline::STAGES[$h->to_stage] ?? $h->to_stage }}</span>
                        @if ($h->from_stage && $h->from_stage !== $h->to_stage)<span class="text-ink-faint">from {{ SalesPipeline::STAGES[$h->from_stage] ?? $h->from_stage }}</span>@endif
                        @if ($h->to_status && $h->to_status !== $h->from_status)<span class="text-ink-faint">· {{ SalesPipeline::STATUSES[$h->to_status] ?? $h->to_status }}</span>@endif
                        @if ($h->outcome)<span class="text-ink-faint">· {{ SalesPipeline::OUTCOMES[$h->outcome] }}</span>@endif
                        <span class="block text-xs text-ink-faint">{{ $h->created_at?->format('d M Y H:i') }} · {{ $h->user?->name ?? 'System' }} · {{ SalesPipeline::SOURCES[$h->source] ?? $h->source }}</span>
                        @if ($h->note)<span class="block text-ink-muted">{{ $h->note }}</span>@endif
                    </li>
                @endforeach
            </ol>
        </section>
    </div>
</x-layout>
