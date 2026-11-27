<x-layout title="Supervisors">
        <x-page-header
            title="Supervisors"
            :subtitle="$supervisors->count().' Supervisor account(s), each covering their own team of RMs, then Unassigned: RMs with no supervisor and accounts with no RM.'"
            :back="route('dashboard')"
            back-label="Back to dashboard"
        />

        <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint">
                    <tr>
                        <th class="px-4 py-2 font-medium">#</th>
                        <th class="px-4 py-2 font-medium">Name</th>
                        <th class="px-4 py-2 font-medium">RMs on Team</th>
                        <th class="px-4 py-2 font-medium">Clients Under Them</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach ($supervisors as $row)
                        <tr class="hover:bg-panel-muted transition-colors">
                            <td class="px-4 py-3 tabular-nums text-ink-faint">{{ $loop->iteration }}</td>
                            <td class="px-4 py-3 font-medium">{{ $row['supervisor']->name }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ number_format($row['rmCount']) }}</td>
                            <td class="px-4 py-3 tabular-nums">{{ number_format($row['clientCount']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="bg-panel-muted">
                        <td class="px-4 py-3 tabular-nums text-ink-faint">{{ $supervisors->count() + 1 }}</td>
                        <td class="px-4 py-3 font-medium">
                            Unassigned
                            <span class="block text-xs font-normal text-ink-faint">RMs with no supervisor, and accounts with no RM</span>
                        </td>
                        <td class="px-4 py-3 tabular-nums">{{ number_format($unassigned['rmCount']) }}</td>
                        <td class="px-4 py-3 tabular-nums">
                            {{ number_format($unassigned['clientCount']) }}
                            <span class="block text-xs text-ink-faint">
                                {{ number_format($unassigned['clientsOfRmsWithout']) }} held by RMs with no supervisor ·
                                {{ number_format($unassigned['corporationsWithoutRm']) }} clients with no RM ·
                                {{ number_format($unassigned['bodiesWithoutRm']) }} government bodies with no RM
                            </span>
                        </td>
                    </tr>
                </tbody>
                <tfoot class="border-t border-border font-medium">
                    <tr>
                        <td class="px-4 py-3"></td>
                        <td class="px-4 py-3">Total</td>
                        <td class="px-4 py-3 tabular-nums">{{ number_format($supervisors->sum('rmCount') + $unassigned['rmCount']) }}</td>
                        <td class="px-4 py-3 tabular-nums">{{ number_format($supervisors->sum('clientCount') + $unassigned['clientCount']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
</x-layout>
