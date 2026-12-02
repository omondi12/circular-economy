<x-layout title="Assign RMs">

        <x-page-header
            title="Assign RMs"
            subtitle="Clients follow their state department now - assign one there and every client under it shows that RM immediately. Direct client assignment is still available as a one-off exception. Ministry assignment only scopes an RM's own collection-entry form."
            :back="route('admin.dashboard')"
            back-label="Back to admin"
        />

        <div class="inline-flex flex-wrap rounded-lg border border-border bg-white p-1 text-sm mb-6">
            @foreach ((auth()->user()->isAdmin() || auth()->user()->canAllocateRms() ? ['ministries' => 'Ministries', 'state-departments' => 'State Departments', 'institutions' => 'Institutions', 'clients' => 'Clients', 'supervisors' => 'Supervisors', 'allocation' => 'Areas & rules'] : ['ministries' => 'Ministries', 'state-departments' => 'State Departments', 'institutions' => 'Institutions', 'clients' => 'Clients']) as $key => $label)
                <a
                    href="{{ $key === 'allocation' ? route('admin.allocation.index') : route('admin.assign-rms', ['view' => $key]) }}"
                    @class([
                        'px-3 py-1.5 rounded-md font-medium transition-colors whitespace-nowrap',
                        'bg-brand-700 text-white' => $view === $key,
                        'text-ink-faint hover:text-ink' => $view !== $key,
                    ])
                >
                    {{ $label }}
                </a>
            @endforeach
        </div>

        @if ($view === 'ministries')
            <div class="flex items-center justify-between mb-4">
                <p class="text-sm text-ink-faint">{{ $ministries->count() }} ministries.</p>
                @if (auth()->user()->isAdmin())
                    <form
                        method="POST" action="{{ route('admin.assign-rms.ministries.distribute') }}"
                        onsubmit="return confirm('This recomputes every ministry\'s assignment from scratch (2 named exceptions + round-robin), overwriting any manual assignments made above. Continue?')"
                    >
                        @csrf
                        <button type="submit" class="btn btn-pay">
                            Distribute Automatically
                        </button>
                    </form>
                @endif
            </div>

            <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint">
                        <tr>
                            <th class="px-4 py-2 font-medium">Ministry</th>
                            <th class="px-4 py-2 font-medium">Currently Assigned</th>
                            <th class="px-4 py-2 font-medium">Assign To</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @foreach ($ministries as $ministry)
                            <tr class="hover:bg-panel-muted transition-colors">
                                <td class="px-4 py-3 font-medium max-w-md">
                                    <div class="line-clamp-2">{{ $ministry->name }}</div>
                                </td>
                                <td class="px-4 py-3 text-ink-muted">
                                    {{ $ministry->assignedRm->name ?? '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    <form method="POST" action="{{ route('admin.assign-rms.ministries.update', $ministry) }}">
                                        @csrf
                                        <select
                                            name="assigned_rm_id" onchange="this.form.submit()"
                                            class="field-control w-auto"
                                        >
                                            <option value="">— Unassigned —</option>
                                            @foreach ($rms as $rm)
                                                <option value="{{ $rm->id }}" @selected($ministry->assigned_rm_id === $rm->id)>{{ $rm->name }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @elseif ($view === 'state-departments')
            <p class="text-sm text-ink-faint mb-4">
                {{ $stateDepartments->count() }} state department(s). Assign each one to the RM covering it directly, finer than a ministry-wide assignment.
                @if (auth()->user()->canManageStateDepartmentContacts())
                    The contact person is who that RM reaches out to there.
                @endif
            </p>

            <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint">
                        <tr>
                            <th class="px-4 py-2 font-medium">State Department</th>
                            <th class="px-4 py-2 font-medium">Ministry</th>
                            <th class="px-4 py-2 font-medium">Contact Person</th>
                            <th class="px-4 py-2 font-medium">Currently Assigned</th>
                            <th class="px-4 py-2 font-medium">Assign To</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($stateDepartments as $department)
                            <tr class="hover:bg-panel-muted transition-colors align-top">
                                <td class="px-4 py-3 font-medium max-w-md">
                                    <div class="line-clamp-2">{{ $department->name }}</div>
                                </td>
                                <td class="px-4 py-3 text-ink-faint max-w-xs">
                                    <div class="line-clamp-2">{{ $department->parent->name ?? '—' }}</div>
                                </td>
                                <td class="px-4 py-3 min-w-[220px]">
                                    @if (auth()->user()->canManageStateDepartmentContacts())
                                        <form method="POST" action="{{ route('admin.assign-rms.state-departments.contact', $department) }}" class="flex flex-col gap-1.5">
                                            @csrf
                                            <input
                                                type="text" name="contact_person_name" value="{{ $department->contact_person_name }}"
                                                placeholder="Contact person name"
                                                class="w-full rounded-md border border-border bg-white px-2 py-1 text-xs text-ink placeholder:text-ink-faint focus:outline-none focus:ring-2 focus:ring-brand-600/30 focus:border-brand-600"
                                            >
                                            <input
                                                type="text" name="contact_person_phone" value="{{ $department->contact_person_phone }}"
                                                placeholder="Phone number"
                                                class="w-full rounded-md border border-border bg-white px-2 py-1 text-xs text-ink placeholder:text-ink-faint focus:outline-none focus:ring-2 focus:ring-brand-600/30 focus:border-brand-600"
                                            >
                                            <button type="submit" class="self-start text-xs font-medium text-brand-700 hover:text-brand-800">Save</button>
                                        </form>
                                    @else
                                        <div class="text-ink-muted">{{ $department->contact_person_name ?: '—' }}</div>
                                        <div class="text-xs text-ink-faint tabular-nums">{{ $department->contact_person_phone }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink-muted">
                                    {{ $department->assignedRm->name ?? '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    <form method="POST" action="{{ route('admin.assign-rms.state-departments.update', $department) }}">
                                        @csrf
                                        <select
                                            name="assigned_rm_id" onchange="this.form.submit()"
                                            class="field-control w-auto"
                                        >
                                            <option value="">— Unassigned —</option>
                                            <optgroup label="Relationship Managers">
                                                @foreach ($rms as $rm)
                                                    <option value="{{ $rm->id }}" @selected($department->assigned_rm_id === $rm->id)>{{ $rm->name }}</option>
                                                @endforeach
                                            </optgroup>
                                            <optgroup label="Supervisors">
                                                @foreach ($assignableSupervisors as $supervisor)
                                                    <option value="{{ $supervisor->id }}" @selected($department->assigned_rm_id === $supervisor->id)>{{ $supervisor->name }}</option>
                                                @endforeach
                                            </optgroup>
                                        </select>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5"><x-empty-state title="No state departments visible to you." /></td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($view === 'institutions')
            <p class="text-sm text-ink-faint mb-4">
                Institutions are the government bodies under a state department. Each is an account of its own: assign it to the RM who covers it.
                To give every account with no RM to an RM at once, use <a href="{{ route('admin.allocation.random') }}" class="font-medium text-brand-700">random allocation</a> on Areas &amp; rules.
            </p>

            <form method="GET" class="mb-4">
                <input type="hidden" name="view" value="institutions">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="relative max-w-md flex-1 min-w-[220px]">
                        <input type="text" name="q" value="{{ $search }}" aria-label="Search institutions by name" placeholder="Search institutions by name…" class="field-control pl-4 pr-24">
                        <button type="submit" class="btn btn-primary btn-sm absolute right-1.5 top-1/2 -translate-y-1/2">Search</button>
                    </div>
                    <select name="status" onchange="this.form.submit()" class="field-control w-auto">
                        <option value="" @selected(! $status)>All institutions</option>
                        <option value="assigned" @selected($status === 'assigned')>Assigned only</option>
                        <option value="unassigned" @selected($status === 'unassigned')>Unassigned only</option>
                    </select>
                </div>
                <p class="mt-2 text-xs text-ink-faint">{{ $institutions->count() }} institution(s){{ $search || $status ? ' match' : '' }} · {{ $institutions->whereNull('assigned_rm_id')->count() }} with no RM.</p>
            </form>

            <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint">
                        <tr>
                            <th class="px-4 py-2 font-medium">Institution</th>
                            <th class="px-4 py-2 font-medium">State Department</th>
                            <th class="px-4 py-2 font-medium">Currently Assigned</th>
                            <th class="px-4 py-2 font-medium">Assign To</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($institutions as $institution)
                            <tr class="hover:bg-panel-muted transition-colors align-top">
                                <td class="px-4 py-3 font-medium max-w-md" data-label="Institution"><div class="line-clamp-2">{{ $institution->name }}</div></td>
                                <td class="px-4 py-3 text-ink-faint max-w-xs" data-label="State Department"><div class="line-clamp-2">{{ $institution->parent->name ?? '—' }}</div></td>
                                <td class="px-4 py-3 text-ink-muted" data-label="Currently Assigned">{{ $institution->assignedRm->name ?? '—' }}</td>
                                <td class="px-4 py-3" data-label="Assign To">
                                    <form method="POST" action="{{ route('admin.assign-rms.institutions.update', $institution) }}">
                                        @csrf
                                        <select name="assigned_rm_id" onchange="this.form.submit()" class="field-control w-auto">
                                            <option value="">— Unassigned —</option>
                                            <optgroup label="Relationship Managers">
                                                @foreach ($rms as $rm)
                                                    <option value="{{ $rm->id }}" @selected($institution->assigned_rm_id === $rm->id)>{{ $rm->name }}</option>
                                                @endforeach
                                            </optgroup>
                                            <optgroup label="Supervisors">
                                                @foreach ($assignableSupervisors as $supervisor)
                                                    <option value="{{ $supervisor->id }}" @selected($institution->assigned_rm_id === $supervisor->id)>{{ $supervisor->name }}</option>
                                                @endforeach
                                            </optgroup>
                                        </select>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4"><x-empty-state title="No institutions match." /></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @elseif ($view === 'clients')
            <p class="text-sm text-ink-faint mb-4">
                Clients get their RM from their state department now - assign one there instead of here for a whole portfolio at once. Use the dropdown below only for a one-off exception.
            </p>

            @if (auth()->user()->isAdmin())
                <details class="mb-6 bg-panel border border-border rounded-xl shadow-sm">
                    <summary class="px-5 py-3 text-sm font-semibold text-ink-muted cursor-pointer select-none">+ Add Client</summary>
                    <form method="POST" action="{{ route('admin.assign-rms.clients.store') }}" class="p-5 pt-0 grid grid-cols-1 sm:grid-cols-2 gap-4">
                        @csrf
                        <div>
                            <label for="new_client_name" class="block text-xs font-semibold text-ink-muted mb-1">Client Name *</label>
                            <input type="text" id="new_client_name" name="name" required value="{{ old('name') }}"
                                class="field-control">
                        </div>
                        <div>
                            <label for="new_client_classification" class="block text-xs font-semibold text-ink-muted mb-1">Classification *</label>
                            <select id="new_client_classification" name="classification" required
                                class="field-control">
                                @foreach (['State Corporation', 'TVET Institution', 'Public University', 'County Government', 'Government Department', 'Constitutional Commission', 'Independent Office', 'Judiciary', 'Legislature', 'Private Company'] as $classification)
                                    <option value="{{ $classification }}" @selected(old('classification') === $classification)>{{ $classification }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="new_client_ministry" class="block text-xs font-semibold text-ink-muted mb-1">State Department</label>
                            <select id="new_client_ministry" name="ministry_id"
                                class="field-control">
                                <option value="">— None —</option>
                                @foreach ($stateDepartmentOptions as $department)
                                    <option value="{{ $department->id }}" @selected((string) old('ministry_id') === (string) $department->id)>{{ $department->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="new_client_rm" class="block text-xs font-semibold text-ink-muted mb-1">Assign To</label>
                            <select id="new_client_rm" name="assigned_rm_id"
                                class="field-control">
                                <option value="">— Unassigned —</option>
                                @foreach ($rms as $rm)
                                    <option value="{{ $rm->id }}" @selected((string) old('assigned_rm_id') === (string) $rm->id)>{{ $rm->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="sm:col-span-2">
                            <label for="new_client_ceo" class="block text-xs font-semibold text-ink-muted mb-1">CEO Name</label>
                            <input type="text" id="new_client_ceo" name="ceo_name" value="{{ old('ceo_name') }}"
                                class="field-control" placeholder="Optional">
                        </div>
                        <div class="sm:col-span-2">
                            <button type="submit" class="btn btn-primary">
                                Add Client
                            </button>
                        </div>
                    </form>
                </details>
            @endif

            <form method="GET" class="mb-4">
                <input type="hidden" name="view" value="clients">
                <div class="flex flex-wrap items-center gap-3">
                    <div class="relative max-w-md flex-1 min-w-[220px]">
                        <input
                            type="text" name="q" value="{{ $search }}"
                            aria-label="Search clients by name" placeholder="Search clients by name…"
                            class="field-control pl-4 pr-24"
                        >
                        <button type="submit" class="btn btn-primary btn-sm absolute right-1.5 top-1/2 -translate-y-1/2">
                            Search
                        </button>
                    </div>

                    <select
                        name="status" onchange="this.form.submit()"
                        class="field-control w-auto"
                    >
                        <option value="" @selected(! $status)>All clients</option>
                        <option value="assigned" @selected($status === 'assigned')>Assigned only</option>
                        <option value="unassigned" @selected($status === 'unassigned')>Unassigned only</option>
                    </select>
                </div>
                @if ($search || $status)
                    <a href="{{ route('admin.assign-rms', ['view' => 'clients']) }}" class="inline-block mt-2 text-xs text-ink-faint hover:text-ink-muted">
                        Clear filters ({{ $clients->count() }} match{{ $clients->count() === 1 ? '' : 'es' }})
                    </a>
                @else
                    <p class="mt-2 text-xs text-ink-faint">Showing all {{ $clients->count() }} client(s) visible to you - no pagination, so nothing is hidden on another page.</p>
                @endif
            </form>

            <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint">
                        <tr>
                            <th class="px-4 py-2 font-medium min-w-[260px]">Client</th>
                            <th class="px-4 py-2 font-medium">CEO</th>
                            <th class="px-4 py-2 font-medium">Ministry</th>
                            <th class="px-4 py-2 font-medium">State Department</th>
                            <th class="px-4 py-2 font-medium">Currently Assigned</th>
                            <th class="px-4 py-2 font-medium">Assign To</th>
                            <th class="px-4 py-2 font-medium">Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($clients as $client)
                            <tr class="hover:bg-panel-muted transition-colors align-top">
                                <td class="px-4 py-3 font-medium min-w-[260px] max-w-md">
                                    <div class="line-clamp-3" title="{{ $client->name }}">{{ $client->name }}</div>
                                </td>
                                <td class="px-4 py-3 min-w-[180px]">
                                    @if (auth()->user()->isAdmin())
                                        <form method="POST" action="{{ route('admin.assign-rms.clients.ceo', $client) }}" class="flex items-center gap-1.5">
                                            @csrf
                                            <input
                                                type="text" name="ceo_name" value="{{ $client->ceo_name }}"
                                                placeholder="CEO name"
                                                class="w-full rounded-md border border-border bg-white px-2 py-1 text-xs text-ink placeholder:text-ink-faint focus:outline-none focus:ring-2 focus:ring-brand-600/30 focus:border-brand-600"
                                            >
                                            <button type="submit" class="shrink-0 text-xs font-medium text-brand-700 hover:text-brand-800">Save</button>
                                        </form>
                                    @else
                                        <div class="text-ink-muted">{{ $client->ceo_name ?: '—' }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-ink-faint whitespace-nowrap max-w-xs">
                                    <div class="line-clamp-2">{{ $client->ministryDisplay() }}</div>
                                </td>
                                <td class="px-4 py-3 text-ink-faint whitespace-nowrap max-w-xs">
                                    <div class="line-clamp-2">{{ $client->stateDepartmentDisplay() }}</div>
                                </td>
                                <td class="px-4 py-3 text-ink-muted">
                                    {{ $client->effectiveAssignedRm()->name ?? '—' }}
                                    @if (! $client->assigned_rm_id && $client->effectiveAssignedRm())
                                        <div class="text-xs text-ink-faint">via {{ $client->stateDepartmentDisplay() }}</div>
                                    @endif
                                </td>
                                <td class="px-4 py-3">
                                    <form method="POST" action="{{ route('admin.assign-rms.clients.update', $client) }}">
                                        @csrf
                                        <select
                                            name="assigned_rm_id" onchange="this.form.submit()"
                                            class="field-control w-auto"
                                        >
                                            <option value="">— No override (follow department) —</option>
                                            <optgroup label="Relationship Managers">
                                                @foreach ($rms as $rm)
                                                    <option value="{{ $rm->id }}" @selected($client->assigned_rm_id === $rm->id)>{{ $rm->name }}</option>
                                                @endforeach
                                            </optgroup>
                                            <optgroup label="Supervisors">
                                                @foreach ($assignableSupervisors as $supervisor)
                                                    <option value="{{ $supervisor->id }}" @selected($client->assigned_rm_id === $supervisor->id)>{{ $supervisor->name }}</option>
                                                @endforeach
                                            </optgroup>
                                        </select>
                                    </form>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <a href="{{ route('admin.clients.reports.index', $client) }}" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-md bg-gold-50 text-gold-700 text-xs font-medium hover:bg-gold-100 transition-colors">
                                        Report
                                    </a>
                                    @if (auth()->user()->isAdmin())
                                        <form method="POST" action="{{ route('admin.assign-rms.clients.destroy', $client) }}" class="inline"
                                            onsubmit="return confirm('Delete ' + @js($client->name) + '? This only works if it has no recorded collections, LSOs, or reports.')">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-md bg-red-50 text-red-700 text-xs font-medium hover:bg-red-100 transition-colors">
                                                Delete
                                            </button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7"><x-empty-state title="No clients match this filter." /></td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

        @else
            <p class="text-sm text-ink-faint mb-4">{{ $allRms->count() }} RM(s). Moves an RM to a different supervisor's team - use this to sort out RMs that existed before their supervisor did.</p>

            <div class="bg-panel border border-border rounded-xl overflow-hidden shadow-sm overflow-x-auto">
                <table data-stack class="w-full text-sm">
                    <thead class="bg-brand-50 text-left text-ink-faint">
                        <tr>
                            <th class="px-4 py-2 font-medium">RM</th>
                            <th class="px-4 py-2 font-medium">Currently Reports To</th>
                            <th class="px-4 py-2 font-medium">Assign To Supervisor</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-border">
                        @forelse ($allRms as $rm)
                            <tr class="hover:bg-panel-muted transition-colors">
                                <td class="px-4 py-3 font-medium">{{ $rm->name }}</td>
                                <td class="px-4 py-3 text-ink-muted">{{ $rm->supervisor->name ?? '—' }}</td>
                                <td class="px-4 py-3">
                                    <form method="POST" action="{{ route('admin.assign-rms.supervisor.update', $rm) }}">
                                        @csrf
                                        <select
                                            name="supervisor_id" onchange="this.form.submit()"
                                            class="field-control w-auto"
                                        >
                                            <option value="">— Unassigned —</option>
                                            @foreach ($supervisors as $supervisor)
                                                <option value="{{ $supervisor->id }}" @selected($rm->supervisor_id === $supervisor->id)>{{ $supervisor->name }}</option>
                                            @endforeach
                                        </select>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="3"><x-empty-state title="No RMs yet." /></td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif

    {{-- Every per-row action here (RM dropdowns, CEO/contact saves) is a
         full POST that redirects back(), which used to land at the top of
         the page - painful when the row was far down a long list. Remember
         the scroll position just before submitting and restore it once the
         same page reloads. The dropdowns submit via this.form.submit(),
         which doesn't fire a submit event, hence the change listener too. --}}
    <script>
        (function () {
            const key = 'assign-rms-scroll';
            const here = location.pathname + location.search;

            const remember = () => {
                try {
                    sessionStorage.setItem(key, JSON.stringify({ url: here, y: window.scrollY }));
                } catch (e) {}
            };

            document.addEventListener('submit', (event) => {
                if (!event.defaultPrevented && event.target.method.toLowerCase() === 'post') {
                    remember();
                }
            });

            document.addEventListener('change', (event) => {
                const form = event.target.form;
                if (event.target.tagName === 'SELECT' && form && form.method.toLowerCase() === 'post') {
                    remember();
                }
            });

            try {
                const saved = JSON.parse(sessionStorage.getItem(key) || 'null');
                sessionStorage.removeItem(key);
                if (saved && saved.url === here) {
                    window.scrollTo(0, saved.y);
                }
            } catch (e) {}
        })();
    </script>
</x-layout>
