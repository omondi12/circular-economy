@use('App\Models\SalesRequest')
@use('App\Support\SalesPipeline')
<x-layout :title="\App\Models\SalesRequest::TYPES[$r->type]">
    @php
        $labels = ['job_order_number' => 'Job order', 'lot' => 'Lot', 'reference' => 'Reference', 'reference_date' => 'Reference date', 'start_date' => 'Start date', 'items' => 'Items', 'quantity' => 'Quantity', 'unit' => 'Unit', 'frequency' => 'Frequency', 'planned_collections' => 'Planned collections', 'location' => 'Location', 'site_contact' => 'Site contact', 'value' => 'Value (KES)', 'pricing_basis' => 'Pricing basis', 'payment_terms' => 'Payment terms', 'hazardous' => 'Hazardous', 'special_requirements' => 'Special requirements', 'reason_label' => 'Closing type', 'reason' => 'Reason', 'competitor' => 'Competitor', 'revisit_date' => 'Revisit date', 'rm_comments' => 'RM comments'];
    @endphp
    <x-page-header :title="SalesRequest::TYPES[$r->type].' · '.$client?->name" :subtitle="SalesRequest::STATUSES[$r->status].' · version '.$r->version.' · from '.$r->submitter?->name" :back="route('approvals.index')" back-label="Back to approvals" />

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
        <section class="bg-panel border border-border rounded-xl p-5 shadow-sm min-w-0 lg:col-span-2">
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-sm">
                @foreach ($labels as $key => $label)
                    @continue(! array_key_exists($key, $r->data) || $r->data[$key] === null || $r->data[$key] === '')
                    <div @class(['sm:col-span-2' => in_array($key, ['items', 'reason', 'rm_comments', 'special_requirements'], true)])>
                        <dt class="text-ink-faint">{{ $label }}</dt>
                        <dd class="whitespace-pre-line">{{ match ($key) { 'lot' => SalesPipeline::LOTS[$r->data['lot']] ?? $r->data['lot'], 'hazardous' => $r->data['hazardous'] ? 'Yes' : 'No', 'value' => number_format((float) $r->data['value'], 2), default => $r->data[$key] } }}</dd>
                    </div>
                @endforeach
                @if (! empty($r->data['attachments']) || ! empty($r->data['attachment_path']))
                    <div class="sm:col-span-2"><dt class="text-ink-faint">Attachments</dt><dd class="flex flex-wrap gap-3">
                        @forelse ($r->data['attachments'] ?? [] as $i => $file)<a href="{{ route('approvals.attachment', [$r, $i]) }}" class="text-brand-700 hover:underline">{{ $file['name'] }}</a>@empty<a href="{{ route('approvals.attachment', $r) }}" class="text-brand-700 hover:underline">{{ $r->data['attachment_name'] ?? 'Open' }}</a>@endforelse
                    </dd></div>
                @endif
                @if (! empty($r->data['lso_document']))
                    <div class="sm:col-span-2"><dt class="text-ink-faint">LSO</dt><dd><a href="{{ route('approvals.lso-document', $r) }}" class="text-brand-700 hover:underline">{{ $r->data['lso_document']['name'] }}</a>@if (isset($r->data['lso_amount'])) · KES {{ number_format((float) $r->data['lso_amount']) }}@endif</dd></div>
                @endif
                @if ($ask && ! empty($ask->attachments))
                    <div class="sm:col-span-2"><dt class="text-ink-faint">Sent by {{ $ask->rm?->name ?? 'the RM' }} with their request</dt><dd class="flex flex-wrap gap-3">
                        @foreach ($ask->attachments as $i => $file)<a href="{{ route('job-orders.asks.attachment', [$ask, $i]) }}" class="text-brand-700 hover:underline">{{ $file['name'] }}</a>@endforeach
                    </dd></div>
                @endif
            </dl>
            @if ($r->opportunity)<p class="mt-4 text-sm"><a href="{{ route('pipeline.show', $r->opportunity) }}" class="text-brand-700 hover:underline">Open the opportunity</a></p>@endif
            @if ($r->type === 'job_order' && $r->jobOrder)<p class="mt-1 text-sm">Job order <a href="{{ route('execution.show', $r->jobOrder) }}" class="text-brand-700 hover:underline">{{ $r->jobOrder->number }}</a> is in execution.</p>@endif

            @if ($isSubmitter && $r->status === 'returned' && $r->opportunity)
                <form method="POST" action="{{ route('approvals.resubmit', $r) }}" enctype="multipart/form-data" class="mt-6 border-t border-border pt-4">
                    @csrf @method('PUT')
                    <h2 class="mb-3 font-medium text-ink">Correct and send again</h2>
                    @include('approvals._form', ['type' => $r->type, 'opportunity' => $r->opportunity, 'data' => $r->data])
                    <div class="mt-4 flex justify-end"><button class="btn btn-primary">Send again</button></div>
                </form>
            @endif
        </section>

        <aside class="flex flex-col gap-4">
            @if ($canAct)
                <form method="POST" action="{{ route('approvals.act', $r) }}" class="bg-panel border border-border rounded-xl p-5 shadow-sm flex flex-col gap-3">
                    @csrf
                    <h2 class="font-medium text-ink">Your decision ({{ ['submitted' => 'supervisor', 'with_sales_admin' => 'Sales Admin'][$r->status] ?? 'Head of Sales' }})</h2>
                    @if ($r->status === 'with_sales_admin')
                        <p class="text-xs text-ink-faint">Check it is complete and correct. Pass it to the Head of Sales, or return it to the RM with what to fix.</p>
                    @elseif ($r->jobOrder?->status === 'returned_to_sales')
                        <div class="rounded-lg bg-gold-50 px-3 py-2 text-xs text-ink">
                            <p class="font-medium">The Head of Execution sent job order {{ $r->jobOrder->number }} back: {{ $r->jobOrder->status_reason }}</p>
                            <p class="mt-1"><strong>Return</strong> sends it to {{ $r->submitter?->name ?? 'the Sales Admin' }} to correct; once you approve it again, {{ $r->jobOrder->number }} goes back to the Head of Execution. <strong>Approve</strong> sends it back unchanged. <strong>Reject</strong> closes it for good.</p>
                        </div>
                    @endif
                    <textarea name="comment" rows="3" class="field-control" placeholder="Comment (required to return or reject)" aria-label="Comment"></textarea>
                    <div class="flex flex-wrap gap-2">
                        <button name="action" value="approve" class="btn btn-primary">{{ $r->status === 'with_sales_admin' ? 'Pass to the Head of Sales' : 'Approve' }}</button>
                        <button name="action" value="return" class="btn btn-secondary">Return</button>
                        @unless ($r->status === 'with_sales_admin')
                            <button name="action" value="reject" class="btn btn-secondary">Reject</button>
                        @endunless
                    </div>
                </form>
            @endif
            @if ($isSubmitter && in_array($r->status, [...\App\Models\SalesRequest::PENDING, 'returned'], true))
                <form method="POST" action="{{ route('approvals.withdraw', $r) }}">@csrf<button class="btn btn-secondary">Withdraw</button></form>
            @endif
            <section class="bg-panel border border-border rounded-xl p-5 shadow-sm">
                <h2 class="font-medium text-ink">Approval trail</h2>
                <ol class="mt-3 divide-y divide-border text-sm">
                    @foreach ($r->steps as $step)
                        <li class="py-2"><span class="font-medium">{{ ucfirst($step->action) }}</span> · {{ str_replace('_', ' ', $step->level) }} · {{ $step->user?->name }} <span class="block text-xs text-ink-faint">{{ $step->created_at?->format('d M Y H:i') }} · v{{ $step->version }}</span>@if ($step->comment)<span class="block text-ink-muted">{{ $step->comment }}</span>@endif</li>
                    @endforeach
                </ol>
                @if ($r->isOverdue())<p class="mt-2 text-xs font-medium text-red-700">Waiting longer than {{ SalesRequest::SLA_WORKING_DAYS }} working days.</p>@endif
            </section>
        </aside>
    </div>
</x-layout>
