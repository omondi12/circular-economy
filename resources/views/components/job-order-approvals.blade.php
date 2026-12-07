{{--
    The Head of Operations' job order approvals (2026-12-07, the boss): the figures, then the queue of job orders the
    Head of Sales approved. Approving assigns the Execution Manager automatically (the proposed one, or the one with the
    fewest open job orders); rejecting, with the reason, sends it back to the Head of Sales.
    $summary comes from ExecutionService::approvalSummary().
    <x-job-order-approvals :summary="$approvals" />
--}}
@props(['summary'])

<div class="flex items-baseline justify-between gap-3">
    <h2 class="section-title">Job Order Approvals</h2>
    <a href="{{ route('execution.index') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium whitespace-nowrap">Open Execution →</a>
</div>
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <x-stat-tile label="Waiting for approval" icon="clock" tone="gold" :value="number_format($summary['pending'])" hint="Approved by the Head of Sales, waiting for you" />
    <x-stat-tile label="Approved" icon="circle-check" tone="green" :value="number_format($summary['approved'])" hint="Assigned to an Execution Manager" :href="route('execution.index')" />
    <x-stat-tile label="Rejected" icon="alert-triangle" tone="rose" :value="number_format($summary['rejected'])" hint="Sent back to the Head of Sales" :href="route('execution.index', ['status' => 'returned_to_sales'])" />
    <x-stat-tile label="Execution plans" icon="file-text" tone="violet" :value="number_format($summary['plans'])"
        :hint="number_format($summary['plans_to_review']).' to review · '.number_format($summary['plans_approved']).' approved'" :href="route('execution.index')" />
</div>

<section class="mb-8 bg-panel border border-border rounded-xl p-5 shadow-sm" aria-labelledby="approval-queue">
    <h3 id="approval-queue" class="font-medium text-ink">Waiting for your approval <span class="text-ink-faint tabular-nums">{{ $summary['queue']->count() }}</span></h3>
    <p class="text-xs text-ink-faint">Approve to send it to execution: it is assigned to an Execution Manager automatically. Reject to send it back to the Head of Sales, with the reason.</p>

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
                            <form method="POST" action="{{ route('execution.accept', $jo) }}">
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
