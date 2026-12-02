<x-layout title="Admin">

        <header class="relative mb-8 rounded-2xl bg-gradient-to-br from-brand-700 via-brand-800 to-brand-900 shadow-xl shadow-brand-900/10 px-6 py-7 sm:px-8 sm:py-8 overflow-hidden">
            <div class="absolute -top-16 -right-10 w-64 h-64 rounded-full bg-white/10 blur-2xl"></div>

            <div class="relative flex flex-col sm:flex-row items-center gap-6">
                <div class="flex-1 text-center sm:text-left">
                    <p class="text-white/70 text-xs uppercase tracking-wide">Admin</p>
                    <h1 class="text-xl sm:text-2xl font-semibold text-white">{{ auth()->user()->name }}</h1>
                    <p class="text-sm text-white/80 mt-1">Manage RM accounts and review activity.</p>
                </div>

                <div class="shrink-0 flex items-center gap-2">
                    <a href="{{ route('account.profile.edit') }}" class="inline-flex items-center gap-2 px-4 min-h-10 rounded-lg bg-white/15 ring-1 ring-white/25 text-white text-sm font-medium hover:bg-white/25 transition-colors">
                        <x-icon name="user" size="16" />
                        My Profile
                    </a>
                </div>
            </div>
        </header>

        @php
            $stageTiles = [
                \App\Support\SalesPipeline::PROSPECTING => ['icon' => 'search', 'tone' => 'green', 'hint' => 'Finding the contact and need'],
                \App\Support\SalesPipeline::ENGAGEMENT => ['icon' => 'user', 'tone' => 'teal', 'hint' => 'Talking to the client'],
                \App\Support\SalesPipeline::PROPOSAL => ['icon' => 'file-text', 'tone' => 'violet', 'hint' => 'Proposal sent, compliance in progress'],
                \App\Support\SalesPipeline::NEGOTIATION => ['icon' => 'scale', 'tone' => 'gold', 'hint' => 'Agreeing the terms'],
                \App\Support\SalesPipeline::CONTRACTING => ['icon' => 'stamp', 'tone' => 'teal', 'hint' => 'Award or LSO being secured'],
            ];
            $kes = fn (int $minor) => 'KES '.number_format($minor / 100);
            $staleDays = \App\Services\FinanceSummary::STALE_DAYS;
        @endphp

        {{-- Sales pipeline: open opportunities at each stage. Closing ends as a job order or dropped. --}}
        <div class="flex items-baseline justify-between gap-3">
            <h2 class="section-title">Sales Pipeline</h2>
            <a href="{{ route('sales.dashboard') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium whitespace-nowrap">Sales dashboard →</a>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-6 gap-4 mb-8">
            @foreach ($stageTiles as $stage => $tile)
                <x-stat-tile :label="\App\Support\SalesPipeline::STAGES[$stage]" :icon="$tile['icon']" :tone="$tile['tone']" :value="number_format($opportunitiesByStage[$stage] ?? 0)" :hint="$tile['hint']" :href="route('pipeline.index', ['stage' => $stage])" />
            @endforeach
            <x-stat-tile label="Closing" icon="circle-check" tone="rose"
                :value="number_format($opportunitiesByStage[\App\Support\SalesPipeline::CLOSING] ?? 0)"
                :hint="number_format($opportunitiesWon).' became job orders · '.number_format($opportunitiesDropped).' dropped'"
                :href="route('pipeline.index', ['stage' => \App\Support\SalesPipeline::CLOSING])" />
        </div>

        {{-- Execution pipeline: job orders being delivered. --}}
        <div class="flex items-baseline justify-between gap-3">
            <h2 class="section-title">Execution Pipeline</h2>
            <a href="{{ route('lso-execution.index') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium whitespace-nowrap">Execution dashboard →</a>
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 mb-8">
            <x-stat-tile label="Job orders" icon="document" tone="violet" :value="number_format($execution['count'])" :hint="number_format($jobOrdersAwaitingApproval).' waiting for approval · '.number_format($execution['unassigned']).' for the Head of Operations'" :href="route('execution.index')" />
            <x-stat-tile label="In progress" icon="refresh" tone="green" :value="number_format($execution['in_progress'])" :hint="number_format($execution['on_hold']).' on hold'" :href="route('execution.index', ['status' => 'in_progress'])" />
            <x-stat-tile label="Stalled" icon="alert-triangle" tone="rose" :value="number_format($execution['stalled'])" :hint="'No stage movement in '.\App\Support\ExecutionPipeline::STALE_DAYS.'+ days'" :href="route('lso-execution.index')" />
            <x-stat-tile label="Completed" icon="circle-check" tone="teal" :value="number_format($execution['completed'])" :hint="'Handed to Finance · '.number_format($execution['closed']).' cancelled or returned'" :href="route('execution.index', ['status' => 'completed'])" />
            <x-stat-tile label="SLA breaches" icon="clock" tone="gold" :value="number_format($execution['sla_breaches'])" :hint="number_format($execution['doc_backlog']).' waiting for a stage document'" :href="route('lso-execution.index')" />
        </div>

        {{-- Finance pipeline: read only, from payments and revenue Finance confirmed. --}}
        <div class="flex items-baseline justify-between gap-3">
            <h2 class="section-title">Finance Pipeline</h2>
            <a href="{{ route('orders.index') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium whitespace-nowrap">Orders →</a>
        </div>
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-8">
            <x-stat-tile label="Orders" icon="inbox" tone="green" :value="$kes($finance['value'])" :hint="number_format($finance['count']).' order(s) · '.number_format($finance['executed']).' fully paid'.($finance['cancelled'] ? ' · '.number_format($finance['cancelled']).' cancelled not counted' : '')" :href="route('orders.index')" />
            <x-stat-tile label="Collected" icon="stamp" tone="teal" :value="$kes($finance['received'])" :hint="($finance['pct'] !== null ? $finance['pct'].'%' : '0%').' of the value'" :href="route('lso-execution.index')" />
            <x-stat-tile label="Balance" icon="building-bank" tone="gold" :value="$kes($finance['balance'])" hint="Still to be collected" :href="route('lso-execution.index')" />
            <x-stat-tile label="Payment stalled" icon="alert-triangle" tone="rose" :value="number_format($finance['stale'])" :hint="'Issued '.$staleDays.'+ days ago, nothing paid'" :href="route('lso-execution.index')" />
        </div>

        <h2 class="section-title">People &amp; RM Operations</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-8">
            <x-stat-tile
                :label="$isSupervisor ? 'My Relationship Managers' : 'Relationship Managers'"
                :value="number_format($userCount)" hint="Tap to manage accounts" icon="building" tone="teal"
                :href="route('admin.users')"
            />
            @if ($isSupervisor)
                <x-stat-tile label="My Client Reports" :value="number_format($reportCount)" hint="Reports you've personally logged" icon="calendar" tone="violet" :href="route('reports.index')" />
            @else
                <x-stat-tile label="Supervisors" :value="number_format($supervisorCount)" hint="Tap to manage accounts" icon="user" tone="violet" :href="route('admin.users')" />
            @endif
            <x-stat-tile
                :label="$isSupervisor ? 'My Client Coverage' : 'Client Coverage'"
                :value="number_format($assignedClientCount)"
                :hint="$unassignedClientCount > 0 ? number_format($unassignedClientCount).' still need an RM' : 'Every client has an RM assigned'"
                icon="building" tone="green"
                :href="route('admin.assign-rms', ['view' => 'clients'])"
            />
            <x-stat-tile
                label="Ministries"
                :value="number_format($ministryTotal)"
                :hint="number_format($ministriesWithRm).' with an RM assigned'"
                icon="building-community" tone="gold"
                :href="route('admin.assign-rms')"
            />
            <x-stat-tile label="Total Submissions" :value="number_format($submissionCount)" hint="Across all RMs and legacy data" icon="document" tone="gold" :href="route('dashboard')" />
            @unless ($isSupervisor)
                <x-stat-tile label="Client Reports" :value="number_format($reportCount)" hint="Daily engagement reports logged" icon="calendar" tone="violet" :href="route('reports.index')" />
            @endunless
        </div>

        {{-- LSO Activity & Revenue: the core business activity - what's happening and what it's worth. --}}
        <h2 class="section-title">LSO Activity &amp; Revenue</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 mb-8">
            <x-stat-tile
                label="LSOs" :value="number_format($lsoCount)"
                :hint="$lsoCount > 0
                    ? number_format($lsoFullyPaidCount).' fully paid · '.number_format($lsoInProgressCount).' in progress'.($lsoCancelledCount > 0 ? ' · '.number_format($lsoCancelledCount).' cancelled' : '')
                    : 'No LSOs recorded yet'"
                icon="document" tone="gold" :href="route('admin.lsos.index')"
            />
            <x-stat-tile
                label="Confirmed Collected" :value="'KES '.number_format($lsoTotalConfirmedMinor / 100)"
                :hint="'KES '.number_format($lsoTotalOutstandingMinor / 100).' outstanding · KES '.number_format($lsoTotalOriginalMinor / 100).' total LSO value'"
                icon="stamp" tone="teal" :href="route('admin.lsos.index')"
            />
        </div>

        {{-- Performance & Approvals: how the operation is doing, and the
             requisitions (a separate transport/airtime workflow) waiting on action. --}}
        <h2 class="section-title">Performance &amp; Approvals</h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-8">
            <x-stat-tile
                label="Target Achievement"
                :value="$targetAchievementAverage !== null ? number_format($targetAchievementAverage, 1).'%' : 'No active targets'"
                :hint="$targetAchievementAverage !== null ? 'Across '.number_format($activeTargetCount).' target(s) for '.number_format($activeTargetRmCount).' RM(s) this period' : 'Set a target for the current period'"
                icon="scale" tone="violet" :href="route('admin.rm-targets.index')"
            />
            <x-stat-tile label="RM Performance" value="View" :hint="$isSupervisor ? 'Ministries and activity per RM on your team' : 'Ministries and activity per RM'" icon="landmark" tone="rose" :href="route('admin.rm-performance')" />
            <x-stat-tile
                label="Requisitions" :value="number_format($requisitionPendingCount)"
                :hint="($isSupervisor || $isExecutionManager) ? 'My pending transport/airtime requests' : 'Pending transport/airtime requests to approve'"
                icon="calendar" tone="teal"
                :href="($isSupervisor || $isExecutionManager) ? route('requisitions.mine') : route('admin.requisitions.index')"
            />
        </div>

        {{-- Plain navigation/actions - deliberately not stat cards, since they're not statistics. --}}
        <h2 class="section-title">Quick Actions</h2>
        <div class="flex flex-wrap gap-2 mb-8">
            <a href="{{ route('admin.assign-rms') }}" class="btn btn-secondary">
                <x-icon name="user" size="15" /> Assign RMs
            </a>
            <a href="{{ route('admin.assign-rms', ['view' => 'clients']) }}" class="btn btn-secondary">
                <x-icon name="building-community" size="15" /> Clients &amp; Reports
            </a>
            @unless ($isSupervisor)
                <a href="{{ route('state-corporations.export') }}" class="btn btn-secondary">
                    <x-icon name="file-text" size="15" /> Download Clients
                </a>
            @endunless
            <a href="{{ route('admin.audit-log') }}" class="btn btn-secondary">
                <x-icon name="scale" size="15" /> Audit Log
            </a>
            @unless ($isSupervisor || $isExecutionManager)
                <a href="{{ route('admin.nawiri-treasury.edit') }}" class="btn btn-secondary">
                    <x-icon name="building-bank" size="15" /> Nawiri Treasury
                </a>
            @endunless
        </div>

        <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm">
            <div class="px-5 py-4 border-b border-border flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-muted">Recent Activity{{ $isSupervisor ? ' - Your Team' : '' }}</h2>
                <a href="{{ route('admin.audit-log') }}" class="text-sm text-brand-700 hover:text-brand-800 font-medium">View full log →</a>
            </div>
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint">
                    <tr>
                        <th class="px-4 py-2 font-medium">Who</th>
                        <th class="px-4 py-2 font-medium">Action</th>
                        <th class="px-4 py-2 font-medium">When</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($recentAuditLog as $entry)
                        <tr>
                            <td class="px-4 py-3 font-medium">{{ $entry->user?->name ?? 'System' }}</td>
                            <td class="px-4 py-3 text-ink-muted">{{ $entry->action }}</td>
                            <td class="px-4 py-3 whitespace-nowrap text-ink-faint">{{ $entry->created_at->format('d M Y, H:i') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3"><x-empty-state title="No activity recorded yet." /></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
</x-layout>
