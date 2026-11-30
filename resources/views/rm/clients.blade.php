<x-layout title="My Clients">
        <x-page-header
            title="My Clients"
            subtitle="Every client assigned to you, their CEO and state department contact, and where to log an engagement report."
            :back="route($routePrefix === 'rm' ? 'rm.dashboard' : 'admin.dashboard')"
            back-label="Back to my dashboard"
        />

        <form method="GET" class="mb-4">
            <div class="relative max-w-md">
                <input
                    type="text" name="q" value="{{ $search }}"
                    aria-label="Search my clients by name" placeholder="Search my clients by name…"
                    class="field-control pl-4 pr-24"
                >
                <button type="submit" class="btn btn-primary btn-sm absolute right-1.5 top-1/2 -translate-y-1/2">
                    Search
                </button>
            </div>
            @if ($search)
                <a href="{{ route($routePrefix.'.clients.index') }}" class="inline-block mt-2 text-xs text-ink-faint hover:text-ink-muted">
                    Clear search ({{ $clients->count() }} match{{ $clients->count() === 1 ? '' : 'es' }})
                </a>
            @endif
        </form>

        <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
            <table data-stack class="w-full text-sm">
                <thead class="bg-brand-50 text-left text-ink-faint">
                    <tr>
                        <th class="px-4 py-2 font-medium">Client</th>
                        <th class="px-4 py-2 font-medium">CEO</th>
                        <th class="px-4 py-2 font-medium">Ministry</th>
                        <th class="px-4 py-2 font-medium">State Department</th>
                        <th class="px-4 py-2 font-medium">Department Contact</th>
                        <th class="px-4 py-2 font-medium">Reports Logged</th>
                        <th class="px-4 py-2 font-medium"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @forelse ($clients as $client)
                        <tr class="hover:bg-panel-muted transition-colors align-top">
                            <td class="px-4 py-3 font-medium">{{ $client->name }}</td>
                            <td class="px-4 py-3 text-ink-muted">{{ $client->ceo_name ?: '—' }}</td>
                            <td class="px-4 py-3 text-ink-muted whitespace-nowrap max-w-xs">
                                <div class="line-clamp-2">{{ $client->ministryDisplay() }}</div>
                            </td>
                            <td class="px-4 py-3 text-ink-muted whitespace-nowrap max-w-xs">
                                <div class="line-clamp-2">{{ $client->stateDepartmentDisplay() }}</div>
                            </td>
                            <td class="px-4 py-3 text-ink-muted">
                                @if ($client->stateDepartmentContactName() || $client->stateDepartmentContactPhone())
                                    <div>{{ $client->stateDepartmentContactName() ?: '—' }}</div>
                                    <div class="text-xs text-ink-faint tabular-nums">{{ $client->stateDepartmentContactPhone() }}</div>
                                @else
                                    —
                                @endif
                            </td>
                            <td class="px-4 py-3 tabular-nums text-ink-muted">{{ number_format($client->reports_count) }}</td>
                            <td class="px-4 py-3 text-right">
                                <a href="{{ route($routePrefix.'.clients.reports.index', $client) }}" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-md bg-gold-50 text-gold-700 text-xs font-medium hover:bg-gold-100 transition-colors">
                                    Log Report
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7"><x-empty-state title="No clients assigned to you yet." /></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($entities->isNotEmpty())
            <h2 class="mt-8 mb-3 font-medium text-ink">Ministries, state departments and institutions <span class="text-sm font-normal text-ink-faint">· {{ $entities->count() }}</span></h2>
            <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint"><tr><th class="px-4 py-2 font-medium">Name</th><th class="px-4 py-2 font-medium">Type</th><th class="px-4 py-2 font-medium">Reports</th><th class="px-4 py-2 font-medium"></th></tr></thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($entities as $entity)
                            <tr class="hover:bg-panel-muted transition-colors">
                                <td class="px-4 py-3 font-medium">{{ $entity->name }}</td>
                                <td class="px-4 py-3 text-ink-muted">{{ [1 => 'Ministry', 2 => 'State department', 3 => 'Institution'][$entity->level] ?? '—' }}</td>
                                <td class="px-4 py-3 tabular-nums text-ink-muted">{{ number_format($entity->reports_count) }}</td>
                                <td class="px-4 py-3 text-right"><a href="{{ route($routePrefix.'.entities.reports.index', $entity) }}" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-md bg-gold-50 text-gold-700 text-xs font-medium hover:bg-gold-100 transition-colors">Log Report</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
</x-layout>
