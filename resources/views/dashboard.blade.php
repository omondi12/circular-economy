<x-layout>

    {{-- Live ticker --}}
    @if ($recent->isNotEmpty())
        <div class="border-y border-border bg-panel-muted -mx-4 sm:-mx-6 lg:-mx-8 px-4 sm:px-6 lg:px-8 py-3 mb-10 overflow-hidden marquee-mask">
            <div class="flex gap-10 ticker-track w-max">
                @for ($rep = 0; $rep < 2; $rep++)
                    @foreach ($recent->take(8) as $item)
                        <span class="flex items-center gap-2 text-xs text-ink-muted whitespace-nowrap">
                            <span class="w-1.5 h-1.5 rounded-full bg-brand-500 shrink-0"></span>
                            <span class="font-medium text-ink">{{ \Illuminate\Support\Str::limit($item->entity_name, 32) }}</span>
                            {{ __('logged a submission') }}
                            <span class="text-ink-faint">· {{ $item->collection_date->diffForHumans() }}</span>
                        </span>
                    @endforeach
                @endfor
            </div>
        </div>
    @endif

    {{-- Stat cards --}}
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4 mb-10">
        <x-stat-tile
            label="Ministries" icon="landmark" tone="rose"
            :value="number_format($ministryTotal)"
            :hint="number_format($ministryParticipating).' have submitted - includes the Presidency and Council of Governors'"
            :href="route('ministries.index')"
        />
        <x-stat-tile
            label="State Departments" icon="stamp" tone="teal"
            :value="number_format($stateDepartmentTotal)"
            :hint="number_format($stateDepartmentHandledCount).' have an RM handling them'"
            :href="route('state-departments.index')"
        />
        <x-stat-tile
            label="Clients" icon="building" tone="violet"
            :value="number_format($stateCorpTotal + $governmentBodyTotal)"
            :hint="number_format($stateCorpTotal).' client organisations and '.number_format($governmentBodyTotal).' ministries, state departments and institutions. Assigned: '.number_format($assignedClientCount + $governmentBodyAssigned).' - Unassigned: '.number_format($unassignedClientCount + $governmentBodyTotal - $governmentBodyAssigned)"
            :href="route('state-corporations.index')"
        />
        <x-stat-tile
            label="Material Items" icon="scale" tone="gold"
            :value="number_format($materialItemCount)"
            hint="Across Lot 1 (Sale) and Lot 2 (Disposal)"
            :href="route('material-items.index')"
        />
        <x-stat-tile
            label="Feasibility Study" icon="document" tone="green"
            :value="number_format($totalSubmissions)"
            hint="RM submissions - by agent, materials, ministry or state corporation"
            :href="route('feasibility-study.index')"
        />
        <x-stat-tile
            label="Client Reports" icon="calendar" tone="teal"
            :value="number_format($reportCount)"
            hint="Daily engagement reports logged by RMs"
            :href="route('reports.index')"
        />
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-10">
        <x-stat-tile
            label="Relationship Managers" icon="building" tone="teal"
            :value="number_format($rmCount)"
            hint="Active RM accounts"
            :href="route('relationship-managers.index')"
        />
        <x-stat-tile
            label="Orders" icon="document" tone="violet"
            :value="number_format($orderCount)"
            hint="Sale LSOs and disposal service orders, with what is received or confirmed"
            :href="route('orders.index')"
        />
        <x-stat-tile
            label="LSO Execution" icon="stamp" tone="green"
            value="View"
            hint="How much of each order has been collected, by supervisor and RM"
            :href="route('lso-execution.index')"
        />
        <x-stat-tile
            label="Report Analysis" icon="alert-triangle" tone="rose"
            value="View"
            hint="Clients to prioritise, RMs working well, new and not active"
            :href="route('reports.analysis')"
        />
        <x-stat-tile
            label="Facilitation" icon="calendar" tone="gold"
            value="View"
            hint="Transport &amp; airtime requests (PIN required)"
            :href="route('requisitions.public')"
        />
    </div>

</x-layout>
