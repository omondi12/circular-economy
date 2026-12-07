{{--
    Job order approvals in execution (2026-12-07, the boss): the figures, then the Head of Execution's queue of job
    orders the Head of Sales approved (approve, or reject with the reason back to the Head of Sales), then the Execution
    Admin's queue of approved ones to assign to an Execution Manager (the proposed one, or another).
    $summary comes from ExecutionService::approvalSummary(); shown to whoever ExecutionService::canAssign().
    <x-job-order-approvals :summary="$approvals" />
--}}
@props(['summary'])
@php
    $execution = app(\App\Services\ExecutionService::class);
    $canApprove = $execution->canApprove(auth()->user());
@endphp

<div class="flex items-baseline justify-between gap-3">
    <h2 class="section-title">Job Order Approvals</h2>
    <a href="{{ route('execution.index') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium whitespace-nowrap">Open Execution →</a>
</div>
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <x-stat-tile label="Waiting for approval" icon="clock" tone="gold" :value="number_format($summary['pending'])" hint="Approved by the Head of Sales, with the Head of Execution" />
    <x-stat-tile label="Waiting to be assigned" icon="user" tone="violet" :value="number_format($summary['to_assign']->count())" hint="Approved, with the Execution Admin" />
    <x-stat-tile label="In execution" icon="circle-check" tone="green" :value="number_format($summary['approved'])" hint="Assigned to an Execution Manager" :href="route('execution.index')" />
    <x-stat-tile label="Rejected" icon="alert-triangle" tone="rose" :value="number_format($summary['rejected'])" hint="Sent back to the Head of Sales" :href="route('execution.index', ['status' => 'returned_to_sales'])" />
</div>

@if ($canApprove)
    <section class="mb-6 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="approval-queue">
        <h3 id="approval-queue" class="font-medium text-ink">Waiting for your approval <span class="text-ink-faint tabular-nums">{{ $summary['queue']->count() }}</span></h3>
        <p class="text-xs text-ink-faint">Approve to send it to the Execution Admin, who assigns the Execution Manager. Reject to send it back to the Head of Sales, with the reason.</p>

        @if ($summary['queue']->isEmpty())
            <p class="mt-3 text-sm text-ink-muted">No job order is waiting for your approval.</p>
        @else
            <ul class="mt-3 divide-y divide-border text-sm">
                @foreach ($summary['queue'] as $jo)
                    <li class="py-3 flex flex-col gap-2" x-data="{ rejecting: false }">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <span>
                                <a href="{{ route('execution.show', $jo) }}" class="font-medium text-brand-700 hover:underline">{{ $jo->number }}</a> · {{ $jo->client()?->name }} · Lot {{ $jo->lot }}
                                <span class="block text-xs text-ink-faint">From {{ $jo->rm?->name ?? '—' }} · {{ $jo->created_at->format('d M Y') }}@if ($jo->value_minor) · KES {{ number_format($jo->value_minor / 100) }}@endif</span>
                            </span>
                            <div class="flex flex-wrap items-center gap-2">
                                <form method="POST" action="{{ route('execution.approve', $jo) }}">
                                    @csrf
                                    <button class="btn btn-primary">Approve</button>
                                </form>
                                <button type="button" class="btn btn-secondary" x-on:click="rejecting = ! rejecting" x-bind:aria-expanded="rejecting">Reject</button>
                            </div>
                        </div>
                        <form method="POST" action="{{ route('execution.reject', $jo) }}" x-show="rejecting" x-cloak class="flex flex-wrap items-end gap-2">
                            @csrf
                            <div class="flex-1 min-w-[16rem]">
                                <label for="reason-{{ $jo->id }}" class="field-label">Why is it rejected?</label>
                                <input id="reason-{{ $jo->id }}" name="reason" required minlength="5" maxlength="1000" class="field-control w-full" placeholder="The Head of Sales sees this">
                            </div>
                            <button class="btn btn-danger">Reject and send back</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
@endif

<section class="mb-8 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="assign-queue">
    <h3 id="assign-queue" class="font-medium text-ink">{{ $canApprove ? 'Approved, waiting to be assigned' : 'Waiting for you to assign' }} <span class="text-ink-faint tabular-nums">{{ $summary['to_assign']->count() }}</span></h3>
    <p class="text-xs text-ink-faint">Approved by the Head of Execution. Assign each one to the proposed Execution Manager (the one with the fewest open job orders) or choose another; it then goes into execution.</p>

    @if ($summary['to_assign']->isEmpty())
        <p class="mt-3 text-sm text-ink-muted">No approved job order is waiting to be assigned.</p>
    @else
        <ul class="mt-3 divide-y divide-border text-sm">
            @foreach ($summary['to_assign'] as $jo)
                <li class="py-3 flex flex-wrap items-center justify-between gap-3">
                    <span>
                        <a href="{{ route('execution.show', $jo) }}" class="font-medium text-brand-700 hover:underline">{{ $jo->number }}</a> · {{ $jo->client()?->name }} · Lot {{ $jo->lot }}
                        <span class="block text-xs text-ink-faint">Approved by {{ $jo->executionApprover?->name ?? '—' }} · {{ $jo->execution_approved_at?->format('d M Y') }}</span>
                    </span>
                    <form method="POST" action="{{ route('execution.accept', $jo) }}" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <select name="execution_manager_id" class="field-control" aria-label="Execution Manager for {{ $jo->number }}">
                            @foreach ($summary['managers'] as $m)
                                <option value="{{ $m->id }}" @selected($jo->execution_manager_id === $m->id)>{{ $m->name }}{{ $jo->execution_manager_id === $m->id ? ' (proposed)' : '' }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-primary">Assign</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
</section>
