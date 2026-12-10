<?php

namespace App\Http\Controllers;

use App\Models\ClientReport;
use App\Models\Collection;
use App\Models\GovernmentEntity;
use App\Models\Lso;
use App\Models\Requisition;
use App\Models\ServiceOrder;
use App\Models\StateCorporation;
use App\Models\User;
use App\Support\WasteCategories;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    /**
     * Legacy free-form submissions recorded weight directly in kg columns.
     * Used on its own only where the figure is specifically about that old
     * Paper/Metal/Plastic/... taxonomy (materialsIndex) - Lot categories
     * aren't "materials" in that scheme, so folding Lot data in there would
     * inflate the denominator against numerators that never include it.
     */
    private const TOTAL_KG_SQL = '(paper_kg + metal_kg + plastic_kg + furniture_kg + ewaste_kg + other_kg)';

    /**
     * Legacy kg + Lot rows whose unit is genuinely kg - the only two things
     * that can be safely added together into one "kg" figure. A liter of
     * liquid waste or a ton of solid waste is a different quantity and must
     * never be folded into this.
     */
    private const COMBINED_KG_SQL = '('.self::TOTAL_KG_SQL.")  + (CASE WHEN unit = 'kg' THEN quantity ELSE 0 END)";

    private const LEGACY_COLOR = '#7a4fa0';

    public function index(): View
    {
        $totalSubmissions = Collection::count();

        $ministryParticipating = Collection::whereNotNull('ministry_id')->distinct('ministry_id')->count('ministry_id');
        $ministryTotal = GovernmentEntity::ministries()->count();

        $stateCorpTotal = StateCorporation::count();
        // Every client (2026-11-30, the boss): ministries, state departments and institutions count too, as in Agent 360
        $governmentBodyTotal = GovernmentEntity::count();
        $governmentBodyAssigned = GovernmentEntity::whereNotNull('assigned_rm_id')->count();
        $stateCorpPhase1 = StateCorporation::phaseOne()->count();
        $stateCorpPhase2 = StateCorporation::phaseTwo()->count();
        $assignedClientCount = StateCorporation::effectivelyAssigned()->count();
        $unassignedClientCount = StateCorporation::effectivelyUnassigned()->count();

        // Among assigned clients, how many are covered by a department
        // that also has its Principal Secretary/contact person on file
        // (2026-09-29, per the boss) - a client on a manual override with
        // no department resolved counts as "without", same as one whose
        // department just hasn't had its contact person filled in yet.
        $assignedWithContactCount = StateCorporation::effectivelyAssigned()
            ->with('ministry.parent')
            ->get()
            ->filter(fn (StateCorporation $c) => $c->stateDepartmentContactName() !== null)
            ->count();
        $assignedWithoutContactCount = $assignedClientCount - $assignedWithContactCount;

        $rmCount = User::where('role', User::ROLE_RM)->where('is_active', true)->count();

        $stateDepartmentTotal = GovernmentEntity::where('level', GovernmentEntity::LEVEL_STATE_DEPARTMENT)->count();
        $stateDepartmentHandledCount = GovernmentEntity::where('level', GovernmentEntity::LEVEL_STATE_DEPARTMENT)->whereNotNull('assigned_rm_id')->count();

        $materialItemCount = collect(WasteCategories::lots())->sum(fn (array $lot) => count($lot['categories']));

        $reportCount = ClientReport::count();
        $orderCount = Lso::count() + ServiceOrder::count();

        $recent = Collection::query()
            ->orderByDesc('collection_date')
            ->orderByDesc('id')
            ->paginate(15);

        return view('dashboard', [
            'totalSubmissions' => $totalSubmissions,
            'ministryParticipating' => $ministryParticipating,
            'ministryTotal' => $ministryTotal,
            'stateCorpTotal' => $stateCorpTotal,
            'governmentBodyTotal' => $governmentBodyTotal,
            'governmentBodyAssigned' => $governmentBodyAssigned,
            'stateCorpPhase1' => $stateCorpPhase1,
            'stateCorpPhase2' => $stateCorpPhase2,
            'assignedClientCount' => $assignedClientCount,
            'unassignedClientCount' => $unassignedClientCount,
            'assignedWithContactCount' => $assignedWithContactCount,
            'assignedWithoutContactCount' => $assignedWithoutContactCount,
            'rmCount' => $rmCount,
            'stateDepartmentTotal' => $stateDepartmentTotal,
            'stateDepartmentHandledCount' => $stateDepartmentHandledCount,
            'materialItemCount' => $materialItemCount,
            'reportCount' => $reportCount,
            'orderCount' => $orderCount,
            'recent' => $recent,
        ]);
    }

    /**
     * Full "Participating Entities" breakdown - every entity that has ever
     * submitted a collection, not just the homepage's top-10 preview. Each
     * row links into the filtered submissions list for that entity.
     */
    public function entitiesIndex(): View
    {
        $entities = Collection::query()
            ->selectRaw('entity_name, COUNT(*) as submissions, MAX(collection_date) as last_collection_date, '.self::entityQuantitySql())
            ->groupBy('entity_name')
            ->orderByDesc('submissions')
            ->get();

        return view('entities.index', [
            'entities' => $entities,
        ]);
    }

    /**
     * Full "Ministries" breakdown - every ministry from the master
     * hierarchy (now 24: the 22 named ministries plus Council of Governors
     * and the Presidency), not just the ones with submissions so far, so
     * this reads as coverage against the whole government rather than just
     * a list of participants. Each row links into the filtered submissions
     * list, and carries its assigned Coordinator (see
     * DistributeMinistries) so the boss can see who owns what.
     *
     * The search box matches the ministry's own name plus every state
     * department and institution nested under it - loaded eagerly and
     * filtered in memory since the whole tree is only a few hundred rows,
     * the same trade-off RmDashboardController::ministryTree() already
     * makes for the same data.
     */
    public function ministriesIndex(Request $request): View
    {
        $search = $request->string('q')->toString() ?: null;
        $needle = $search ? mb_strtolower($search) : null;

        $ministries = GovernmentEntity::ministries()
            ->orderBy('id')
            ->with(['assignedRm', 'children.children'])
            ->get()
            ->filter(function (GovernmentEntity $ministry) use ($needle) {
                if ($needle === null) {
                    return true;
                }

                if (str_contains(mb_strtolower($ministry->name), $needle)) {
                    return true;
                }

                foreach ($ministry->children as $department) {
                    if (str_contains(mb_strtolower($department->name), $needle)) {
                        return true;
                    }
                    foreach ($department->children as $institution) {
                        if (str_contains(mb_strtolower($institution->name), $needle)) {
                            return true;
                        }
                    }
                }

                return false;
            })
            ->map(function (GovernmentEntity $ministry) {
                $row = Collection::where('ministry_id', $ministry->id)
                    ->selectRaw('COUNT(*) as submissions, '.self::entityQuantitySql())
                    ->first();

                return array_merge(
                    [
                        'id' => $ministry->id,
                        'name' => $ministry->name,
                        'coordinator' => $ministry->assignedRm?->name,
                        'submissions' => (int) $row->submissions,
                    ],
                    self::unitTotalsArray($row)
                );
            })
            ->values();

        return view('ministries.index', [
            'ministries' => $ministries,
            'totalMinistries' => GovernmentEntity::ministries()->count(),
            'search' => $search,
        ]);
    }

    /**
     * One ministry's breakdown by State Department - card per department
     * (including the ones with zero submissions, same "full coverage"
     * reasoning as the ministries index), each card linking into that
     * department's own institution breakdown.
     */
    public function ministryShow(GovernmentEntity $ministry): View
    {
        abort_unless($ministry->level === GovernmentEntity::LEVEL_MINISTRY, 404);

        $ministry->load('assignedRm');

        $overall = Collection::where('ministry_id', $ministry->id)
            ->selectRaw('COUNT(*) as submissions, '.self::entityQuantitySql())
            ->first();

        $departments = $ministry->children()->orderBy('id')->get()
            ->map(fn (GovernmentEntity $dept) => self::withCounts($dept, ['state_department_id' => $dept->id]));

        return view('ministries.show', [
            'ministry' => $ministry,
            'overall' => $overall,
            'departments' => $departments,
        ]);
    }

    /**
     * One state department's breakdown by Institution, plus the full
     * filterable submissions table underneath (terminal level - an
     * institution has no further breakdown). Submissions recorded against
     * the department but with no institution picked (the field is
     * optional, since some departments have no institutions listed at all)
     * get their own "Not specified" card rather than being hidden.
     */
    public function departmentShow(GovernmentEntity $ministry, GovernmentEntity $department, Request $request): View
    {
        abort_unless($ministry->level === GovernmentEntity::LEVEL_MINISTRY, 404);
        abort_unless(
            $department->level === GovernmentEntity::LEVEL_STATE_DEPARTMENT && $department->parent_id === $ministry->id,
            404
        );

        $overall = Collection::where('state_department_id', $department->id)
            ->selectRaw('COUNT(*) as submissions, '.self::entityQuantitySql())
            ->first();

        $institutions = $department->children()->orderBy('id')->get()
            ->map(fn (GovernmentEntity $inst) => self::withCounts($inst, ['institution_id' => $inst->id]));

        $unspecifiedCount = Collection::where('state_department_id', $department->id)->whereNull('institution_id')->count();
        if ($unspecifiedCount > 0) {
            $institutions->push([
                'id' => null,
                'name' => 'Not specified',
                'submissions' => $unspecifiedCount,
            ]);
        }

        // 'none' is a distinct sentinel from "no filter" - it means "only
        // submissions with no institution picked", not "show everything".
        $institutionParam = $request->string('institution')->toString() ?: null;
        $institutionId = ($institutionParam && $institutionParam !== 'none') ? (int) $institutionParam : null;
        $filterUnspecified = $institutionParam === 'none';

        $collections = Collection::where('state_department_id', $department->id)
            ->when($institutionId, fn ($q, $v) => $q->where('institution_id', $v))
            ->when($filterUnspecified, fn ($q) => $q->whereNull('institution_id'))
            ->orderByDesc('collection_date')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('ministries.departments.show', [
            'ministry' => $ministry,
            'department' => $department,
            'overall' => $overall,
            'institutions' => $institutions,
            'collections' => $collections,
            'filters' => ['institution' => $institutionParam],
        ]);
    }

    /**
     * Public directory of every state department - who's handling it (the
     * assigned RM, with photo, from Assign RMs -> State Departments), the
     * parent ministry, the contact person on file, and the clients
     * connected under it (2026-09-28, per the boss). $ministry_id can be
     * assigned at any level (ministry/department/institution) - see
     * StateCorporation::stateDepartmentEntity() - so a department's
     * clients are those pointed straight at it, or at one of its
     * institutions.
     */
    public function stateDepartmentsIndex(): View
    {
        $institutionsByDepartment = GovernmentEntity::where('level', GovernmentEntity::LEVEL_INSTITUTION)
            ->whereNotNull('parent_id')
            ->get(['id', 'parent_id'])
            ->groupBy('parent_id');

        $departments = GovernmentEntity::where('level', GovernmentEntity::LEVEL_STATE_DEPARTMENT)
            ->with(['parent', 'assignedRm'])
            ->orderBy('name')
            ->get()
            ->map(function (GovernmentEntity $department) use ($institutionsByDepartment) {
                $institutionIds = ($institutionsByDepartment->get($department->id) ?? collect())->pluck('id');

                $clients = StateCorporation::where('ministry_id', $department->id)
                    ->orWhereIn('ministry_id', $institutionIds)
                    ->orderBy('name')
                    ->get(['id', 'name']);

                $department->setAttribute('clients', $clients);
                $department->setAttribute('client_total', $clients->count());

                return $department;
            });

        return view('state-departments.index', [
            'departments' => $departments,
            'totalDepartments' => $departments->count(),
            'withPhoneCount' => $departments->filter(fn (GovernmentEntity $d) => $d->contact_person_phone !== null)->count(),
            'handledCount' => $departments->filter(fn (GovernmentEntity $d) => $d->assigned_rm_id !== null)->count(),
        ]);
    }

    /**
     * One state department's full portfolio - the PS, the handling RM
     * (with photo), and every client connected underneath it, each with
     * its own submission count, total quantity and most recent LSO
     * (Local Service Order - the term the field team uses for a
     * Collection entry) so the boss can see collection activity per
     * client without leaving the page. Deliberately links out to each
     * client's own page (state-corporations.show) for the full paginated
     * history rather than duplicating it here.
     */
    public function stateDepartmentShow(GovernmentEntity $department): View
    {
        abort_unless($department->level === GovernmentEntity::LEVEL_STATE_DEPARTMENT, 404);

        $department->load(['parent', 'assignedRm']);

        $institutionIds = GovernmentEntity::where('parent_id', $department->id)
            ->where('level', GovernmentEntity::LEVEL_INSTITUTION)
            ->pluck('id');

        $clients = StateCorporation::where('ministry_id', $department->id)
            ->orWhereIn('ministry_id', $institutionIds)
            ->with(['assignedRm', 'ministry.assignedRm', 'ministry.parent.assignedRm'])
            ->orderBy('name')
            ->get()
            ->map(function (StateCorporation $client) {
                $overall = Collection::where('state_corporation_id', $client->id)
                    ->selectRaw('COUNT(*) as submissions, MAX(collection_date) as last_collection_date, '.self::entityQuantitySql())
                    ->first();

                $client->setAttribute('overall', $overall);
                $client->setAttribute('latest_collections', Collection::where('state_corporation_id', $client->id)
                    ->orderByDesc('collection_date')
                    ->orderByDesc('id')
                    ->limit(5)
                    ->get());

                return $client;
            });

        return view('state-departments.show', [
            'department' => $department,
            'clients' => $clients,
            'totalSubmissions' => (int) $clients->sum(fn (StateCorporation $c) => $c->overall->submissions),
        ]);
    }

    /**
     * "State Corporations" (the boss's Level 2 parastatal category, what
     * this tracker used to loosely call "institutions") - a flat,
     * standalone registry seeded from the official 348-corporation list
     * (see database/data/state_corporations.json), tagged Phase 1 (the
     * boss's named pilot clients) or Phase 2 (everything else). Filterable
     * by phase and by name/cluster search.
     */
    public function stateCorporationsIndex(Request $request): View
    {
        $corporations = $this->stateCorporationsQuery($request)->get();

        return view('state-corporations.index', [
            'corporations' => $corporations,
            'phase1Count' => StateCorporation::phaseOne()->count(),
            'phase2Count' => StateCorporation::phaseTwo()->count(),
            'classifications' => StateCorporation::query()
                ->select('classification')->distinct()->orderBy('classification')->pluck('classification'),
            'rms' => User::assignableRms()->orderBy('name')->get(),
            'filters' => $this->stateCorporationsFilters($request),
        ]);
    }

    /**
     * Same filtered list as stateCorporationsIndex, as a CSV download -
     * the RMs' own "export my clients" button, which just filters the
     * public Clients page down to themselves first (2026-09-14). Public,
     * same as the page it's exporting from; "Excel" here means a CSV that
     * opens in Excel, not a real .xlsx, since nothing in this app needs a
     * spreadsheet library beyond that.
     */
    public function stateCorporationsExport(Request $request): StreamedResponse
    {
        $corporations = $this->stateCorporationsQuery($request)
            ->get();

        $filename = 'clients-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($corporations) {
            $handle = fopen('php://output', 'w');

            // A UTF-8 BOM so Excel doesn't mangle names with accents/special characters.
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, ['Name', 'Classification', 'Ministry', 'State Department', 'RM', 'Supervisor', 'Contact Person', 'Cluster', 'Class', 'Sub-Class', 'Phase']);

            foreach ($corporations as $corp) {
                $rm = $corp->effectiveAssignedRm();

                fputcsv($handle, [
                    $corp->name,
                    $corp->classification,
                    $corp->ministryDisplay(),
                    $corp->stateDepartmentDisplay(),
                    $rm?->name ?? '',
                    $rm?->supervisor?->name ?? '',
                    $corp->latestReport?->contact_person ?? '',
                    $corp->cluster,
                    $corp->class,
                    $corp->subclass,
                    $corp->phase === 1 ? 'Phase 1' : 'Phase 2',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function stateCorporationsQuery(Request $request)
    {
        $filters = $this->stateCorporationsFilters($request);

        return StateCorporation::query()
            ->with(['ministry.parent.assignedRm', 'ministry.assignedRm', 'assignedRm.supervisor', 'latestReport'])
            ->when($filters['phase'], fn ($q, $v) => $q->where('phase', $v))
            ->when($filters['classification'], fn ($q, $v) => $q->where('classification', $v))
            ->when($filters['q'], fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
            ->when($filters['rm'] === 'assigned', fn ($q) => $q->effectivelyAssigned())
            ->when($filters['rm'] === 'unassigned', fn ($q) => $q->effectivelyUnassigned())
            ->when($filters['rm'] && ! in_array($filters['rm'], ['assigned', 'unassigned'], true), fn ($q) => $q->assignedToRm((int) $filters['rm']))
            ->orderBy('phase')
            ->orderBy('cluster')
            ->orderBy('name');
    }

    /**
     * 'assigned' / 'unassigned' are boolean rm filters; anything else is
     * treated as an RM id, so the same dropdown can filter down to one
     * specific RM's clients too.
     */
    private function stateCorporationsFilters(Request $request): array
    {
        return [
            'phase' => $request->integer('phase') ?: null,
            'q' => $request->string('q')->toString() ?: null,
            'classification' => $request->string('classification')->toString() ?: null,
            'rm' => $request->string('rm')->toString() ?: null,
        ];
    }

    /**
     * The public "Relationship Managers" register - who each RM is, who
     * they report to, and how many clients they carry. Behind the
     * homepage's Relationship Managers stat card, which linked nowhere
     * until now (2026-09-07).
     */
    public function relationshipManagersIndex(): View
    {
        $rms = User::assignableRms()
            ->with('supervisor')
            ->withCount(['collections as collection_count', 'requisitions as requisition_count'])
            ->orderBy('name')
            ->get()
            ->each(fn (User $rm) => $rm->setAttribute('client_count', $rm->effectiveStateCorporations()->count()));

        return view('relationship-managers.index', [
            'rms' => $rms,
            'totalClients' => (int) $rms->sum('client_count'),
            'totalCollections' => (int) $rms->sum('collection_count'),
            'totalFacilitations' => (int) $rms->sum('requisition_count'),
            'pendingFacilitations' => Requisition::whereIn('requester_id', $rms->pluck('id'))
                ->where(fn ($q) => $q->where('transport_status', Requisition::STATUS_PENDING)->orWhere('airtime_status', Requisition::STATUS_PENDING))
                ->count(),
        ]);
    }

    /**
     * One RM's full portfolio - photo, basic info, every client assigned to
     * them, every collection they've recorded, and every facilitation
     * request they've made (2026-09-22, per the boss - a single page to
     * "summarize everything about that RM" instead of hunting across the
     * Clients, Submissions and Facilitation pages separately). Facilitation
     * amounts stay behind the same PIN gate as the Facilitation page itself
     * - this page doesn't bypass it.
     */
    public function relationshipManagerShow(User $rm): View
    {
        abort_unless($rm->role === User::ROLE_RM, 404);

        $clients = $rm->effectiveStateCorporations()->with('ministry')->orderBy('name')->get();
        $ministries = $rm->assignedMinistries()->orderBy('name')->get();
        $stateDepartments = $rm->assignedStateDepartments()->with('parent')->orderBy('name')->get();

        $collections = $rm->collections()->orderByDesc('collection_date')->orderByDesc('id')->limit(20)->get();
        $totalCollections = $rm->collections()->count();
        $totalQuantity = $rm->collections()->sum('quantity');

        $requisitions = $rm->requisitions()->orderByDesc('working_day')->orderByDesc('id')->get();
        $pendingCount = $requisitions->filter(fn (Requisition $r) => $r->transport_status === Requisition::STATUS_PENDING || $r->airtime_status === Requisition::STATUS_PENDING)->count();

        return view('relationship-managers.show', [
            'rm' => $rm,
            'clients' => $clients,
            'ministries' => $ministries,
            'stateDepartments' => $stateDepartments,
            'collections' => $collections,
            'totalCollections' => $totalCollections,
            'totalQuantity' => $totalQuantity,
            'requisitions' => $requisitions,
            'pendingCount' => $pendingCount,
            'facilitationUnlocked' => (bool) session('requisition_unlocked'),
        ]);
    }

    /**
     * The public "Supervisors" register - each supervisor's team size and
     * the total clients under them. Behind the homepage's Supervisors stat
     * card, which linked nowhere until now (2026-09-07).
     *
     * After the supervisors, "Unassigned" (2026-11-27, the boss: "Supervisor
     * Number 11"): the active RMs with no supervisor and the clients they
     * hold, and the accounts with no RM at all - state corporations nobody
     * covers and government bodies (ministries, state departments,
     * institutions) with no RM.
     */
    public function supervisorsIndex(): View
    {
        $supervisors = User::where('role', User::ROLE_SUPERVISOR)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (User $supervisor) {
                $rms = $supervisor->rms->where('is_active', true);

                return [
                    'supervisor' => $supervisor,
                    'rmCount' => $rms->count(),
                    'clientCount' => $rms->sum(fn (User $rm) => $rm->effectiveStateCorporations()->count()),
                ];
            });

        $rmsWithout = User::orphanedRms()->where('is_active', true)->pluck('id');
        $unassigned = [
            'rmCount' => $rmsWithout->count(),
            'clientsOfRmsWithout' => $rmsWithout->isEmpty() ? 0 : StateCorporation::assignedToRm($rmsWithout->all())->count(),
            'corporationsWithoutRm' => StateCorporation::query()->with('ministry.parent')->get()
                ->filter(fn (StateCorporation $client) => $client->effectiveAssignedRmId() === null)->count(),
            'bodiesWithoutRm' => GovernmentEntity::query()->whereNull('assigned_rm_id')->count(),
        ];
        $unassigned['clientCount'] = $unassigned['clientsOfRmsWithout'] + $unassigned['corporationsWithoutRm'] + $unassigned['bodiesWithoutRm'];

        return view('supervisors.index', ['supervisors' => $supervisors, 'unassigned' => $unassigned]);
    }

    /**
     * One client's (state corporation / county / polytechnic / etc.) full
     * detail page - classification, ministry, cluster/class, assigned RM,
     * and every submission recorded against it. Mirrors the ministry
     * show/department pattern, collapsed to one page since a client has no
     * further sub-hierarchy the way a ministry has departments.
     */
    public function stateCorporationShow(StateCorporation $stateCorporation): View
    {
        $stateCorporation->load(['ministry.assignedRm', 'ministry.parent.assignedRm', 'assignedRm']);

        $overall = Collection::where('state_corporation_id', $stateCorporation->id)
            ->selectRaw('COUNT(*) as submissions, '.self::entityQuantitySql())
            ->first();

        $collections = Collection::where('state_corporation_id', $stateCorporation->id)
            ->orderByDesc('collection_date')
            ->orderByDesc('id')
            ->paginate(25);

        return view('state-corporations.show', [
            'corporation' => $stateCorporation,
            'overall' => $overall,
            'collections' => $collections,
        ]);
    }

    /**
     * "Material Items" - the Lot 1 / Lot 2 catalog itself (every category,
     * subcategory and the units each one is valid in), not submission
     * data. Each row also carries its own submission count as a light
     * cross-reference into how much that catalog entry has actually been
     * used, without turning this into a duplicate of the weight/lot
     * breakdowns already on the homepage.
     */
    public function materialItemsIndex(): View
    {
        $lots = collect(WasteCategories::lots())->map(function (array $lot, int $lotKey) {
            $categories = collect($lot['categories'])->map(function (array $meta, string $categoryKey) use ($lotKey, $lot) {
                if (! empty($lot['has_subcategories']) && isset($meta['subcategories'])) {
                    $subcategories = collect($meta['subcategories'])->map(function (array $sub, string $subKey) use ($lotKey, $categoryKey) {
                        return [
                            'label' => $sub['label'],
                            'units' => array_map(fn ($u) => WasteCategories::UNIT_LABELS[$u] ?? $u, $sub['units']),
                            'submissions' => Collection::where('lot', $lotKey)->where('category', $categoryKey)->where('subcategory', $subKey)->count(),
                        ];
                    })->values();

                    return [
                        'label' => $meta['label'],
                        'subcategories' => $subcategories,
                        'units' => [],
                        'submissions' => Collection::where('lot', $lotKey)->where('category', $categoryKey)->count(),
                    ];
                }

                return [
                    'label' => $meta['label'],
                    'subcategories' => collect(),
                    'units' => array_map(fn ($u) => WasteCategories::UNIT_LABELS[$u] ?? $u, $meta['units']),
                    'submissions' => Collection::where('lot', $lotKey)->where('category', $categoryKey)->count(),
                ];
            })->values();

            return [
                'lot' => $lotKey,
                'label' => $lot['label'],
                'has_subcategories' => ! empty($lot['has_subcategories']),
                'categories' => $categories,
            ];
        })->values();

        return view('material-items.index', ['lots' => $lots]);
    }

    /**
     * "Feasibility Study" - the RM-submitted survey data itself (what the
     * homepage's old "Total Submissions" card pointed at), browsable by
     * Client or Ministry per the boss's request (2026-09-02) to trim this
     * down from its earlier 4-way agent/materials/ministries/client split -
     * those two other breakdowns are still reachable via their own pages
     * (collections index filters, Material Items), just not tabs here.
     * "By Client" will read as all-zero until the Account Manager
     * availability-survey flow (Level 4) actually writes
     * state_corporation_id on a Collection - the column exists (see the
     * 2026_08_31_000002 migration) but nothing populates it yet, so this
     * view is honestly empty rather than broken.
     */
    public function feasibilityStudyIndex(Request $request): View
    {
        $view = $request->string('view')->toString();
        $view = in_array($view, ['ministries', 'state-corporation'], true) ? $view : 'state-corporation';

        $search = $request->string('q')->toString() ?: null;

        $rows = match ($view) {
            'ministries' => GovernmentEntity::ministries()
                ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
                ->orderBy('id')->get()
                ->map(function (GovernmentEntity $ministry) {
                    $row = Collection::where('ministry_id', $ministry->id)
                        ->selectRaw('COUNT(*) as submissions, '.self::entityQuantitySql())
                        ->first();

                    return array_merge(
                        ['id' => $ministry->id, 'label' => $ministry->name, 'submissions' => (int) $row->submissions],
                        self::unitTotalsArray($row)
                    );
                })->sortByDesc('submissions')->values(),
            'state-corporation' => StateCorporation::query()
                ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
                ->orderBy('name')->get()
                ->map(function (StateCorporation $corp) {
                    $row = Collection::where('state_corporation_id', $corp->id)
                        ->selectRaw('COUNT(*) as submissions, '.self::entityQuantitySql())
                        ->first();

                    return array_merge(
                        ['id' => $corp->id, 'label' => $corp->name, 'submissions' => (int) $row->submissions],
                        self::unitTotalsArray($row)
                    );
                })->sortByDesc('submissions')->values(),
        };

        return view('feasibility-study.index', [
            'view' => $view,
            'rows' => $rows,
            'totalSubmissions' => Collection::count(),
            'search' => $search,
        ]);
    }

    /**
     * @return array{id: int, name: string, submissions: int}
     */
    private static function withCounts(GovernmentEntity $entity, array $where): array
    {
        return [
            'id' => $entity->id,
            'name' => $entity->name,
            'submissions' => Collection::where($where)->count(),
        ];
    }

    /**
     * Per-entity totals, split by unit rather than blended into one number -
     * kg, litres, tonnes, pieces, units, cartons, sets and m3 are all
     * different quantities and must never be added together. Legacy kg
     * columns fold into total_kg since they genuinely are kg.
     */
    private static function entityQuantitySql(): string
    {
        $parts = ['SUM('.self::COMBINED_KG_SQL.') as total_kg'];

        foreach (array_keys(WasteCategories::UNIT_LABELS) as $unit) {
            if ($unit === 'kg') {
                continue;
            }
            $parts[] = "SUM(CASE WHEN unit = '{$unit}' THEN quantity ELSE 0 END) as total_{$unit}";
        }

        return implode(', ', $parts);
    }

    /**
     * Same per-unit split as entityQuantitySql(), but without folding
     * legacy kg into total_kg - used for Lot-scoped breakdowns where legacy
     * rows (lot IS NULL) never appear anyway, so the merge would be a no-op
     * at best and confusing to read at worst.
     */
    private static function unitBreakdownSql(): string
    {
        $parts = [];

        foreach (array_keys(WasteCategories::UNIT_LABELS) as $unit) {
            $parts[] = "SUM(CASE WHEN unit = '{$unit}' THEN quantity ELSE 0 END) as total_{$unit}";
        }

        return implode(', ', $parts);
    }

    /**
     * Flattens an entityQuantitySql() row into a plain ['total_kg' => ...,
     * 'total_tonnes' => ..., ...] array covering every unit - used where a
     * row needs to be rebuilt into a new array (e.g. ministriesIndex()
     * merging in id/name/submissions) rather than passed straight through.
     *
     * @return array<string, float>
     */
    private static function unitTotalsArray(object $row): array
    {
        $out = ['total_kg' => (float) $row->total_kg];

        foreach (array_keys(WasteCategories::UNIT_LABELS) as $unit) {
            if ($unit === 'kg') {
                continue;
            }
            $out["total_{$unit}"] = (float) ($row->{"total_{$unit}"} ?? 0);
        }

        return $out;
    }

    /**
     * @return array<int, array{unit: string, label: string, quantity: float}>
     */
    private static function nonZeroUnits(object $row): array
    {
        $out = [];

        foreach (WasteCategories::UNIT_LABELS as $key => $label) {
            $value = (float) ($row->{"total_{$key}"} ?? 0);
            if ($value > 0) {
                $out[] = ['unit' => $key, 'label' => $label, 'quantity' => $value];
            }
        }

        return $out;
    }

    /**
     * Full weight breakdown - the homepage shows the same chart, but this
     * adds share-of-total and how many distinct entities reported each
     * category, and links each row into the filtered submissions list.
     */
    public function materialsIndex(): View
    {
        $byWeight = self::byWeightCategories();
        $totalKg = (float) $byWeight->sum('kg');

        $byWeight = $byWeight->map(fn (array $row) => $row + [
            'share' => $totalKg > 0 ? $row['kg'] / $totalKg * 100 : 0,
            'entities' => $row['key'] === 'legacy'
                ? Collection::whereNull('lot')->whereRaw(self::TOTAL_KG_SQL.' > 0')->distinct('entity_name')->count('entity_name')
                : Collection::where('lot', $row['lot'])->where('category', $row['category'])
                    ->when($row['subcategory'], fn ($q, $v) => $q->where('subcategory', $v))
                    ->distinct('entity_name')->count('entity_name'),
        ]);

        return view('materials.index', [
            'byWeight' => $byWeight,
            'totalKg' => $totalKg,
        ]);
    }

    /**
     * Every category/subcategory actually recorded in kg - the old legacy
     * Paper/Metal/Plastic/... submissions folded into one "Legacy
     * Submissions" bucket (they predate the Lot/Category structure and
     * were never broken out that way). Data-driven rather than reading a
     * fixed unit off the category config, since a category can now be
     * recorded in more than one unit (e.g. Scrap Materials in kg or
     * Tonnes) - only the rows an RM actually entered in kg count here.
     * Litres, tonnes, m3, pieces, units, cartons and sets are deliberately
     * excluded - they are not the same quantity and don't belong in a
     * weight chart.
     *
     * @return \Illuminate\Support\Collection<int, array{key: string, lot: ?int, category: ?string, subcategory: ?string, label: string, kg: float, color: string}>
     */
    private static function byWeightCategories(): \Illuminate\Support\Collection
    {
        $rows = collect();

        $legacyKg = (float) Collection::whereNull('lot')->selectRaw('SUM('.self::TOTAL_KG_SQL.') as total')->value('total');
        if ($legacyKg > 0) {
            $rows->push(['key' => 'legacy', 'lot' => null, 'category' => null, 'subcategory' => null, 'label' => 'Legacy Submissions', 'kg' => $legacyKg, 'color' => self::LEGACY_COLOR]);
        }

        $kgRows = Collection::whereNotNull('lot')
            ->where('unit', 'kg')
            ->selectRaw('lot, category, subcategory, SUM(quantity) as kg')
            ->groupBy('lot', 'category', 'subcategory')
            ->having('kg', '>', 0)
            ->get();

        foreach ($kgRows as $row) {
            $lot = (int) $row->lot;
            $label = WasteCategories::subcategoryLabel($lot, $row->category, $row->subcategory)
                ?? WasteCategories::categoryLabel($lot, $row->category)
                ?? $row->category;
            $fullLabel = $label.' ('.WasteCategories::shortLotLabel($lot).')';

            $rows->push([
                'key' => $row->category.'|'.($row->subcategory ?? ''),
                'lot' => $lot,
                'category' => $row->category,
                'subcategory' => $row->subcategory,
                'label' => $fullLabel,
                'kg' => (float) $row->kg,
                'color' => self::colorFor($fullLabel),
            ]);
        }

        return $rows->sortByDesc('kg')->values();
    }

    /**
     * Deterministic color per label (same label always -> same color) via a
     * hue rotation - the category/subcategory list is now large and
     * data-driven (dozens of possible combinations), so a hand-picked fixed
     * palette isn't practical here the way it is for the small, fixed set
     * of homepage stat tiles.
     */
    private static function colorFor(string $label): string
    {
        $hue = crc32($label) % 360;

        return sprintf('hsl(%d, 55%%, 38%%)', $hue);
    }
}
