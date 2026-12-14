<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\ClientReport;
use App\Models\Collection;
use App\Models\GovernmentEntity;
use App\Models\Lso;
use App\Models\LsoLot;
use App\Models\LsoPayment;
use App\Models\Opportunity;
use App\Models\Requisition;
use App\Models\RmTarget;
use App\Models\SalesRequest;
use App\Models\ServiceOrder;
use App\Models\StateCorporation;
use App\Models\User;
use App\Services\ExecutionDashboard;
use App\Services\ExecutionService;
use App\Services\FinanceSummary;
use App\Services\OpportunityService;
use App\Support\PhoneNumber;
use App\Support\WasteCategories;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class AdminController extends Controller
{
    /**
     * The admin dashboard: every figure across the organisation.
     */
    public function dashboard(ExecutionDashboard $execution, FinanceSummary $finance, OpportunityService $opportunities, ExecutionService $jobOrders): View
    {
        $viewer = auth()->user();
        $isExecutionManager = $viewer->isManagementStaff();

        // LSO financial summary for the dashboard's KPI tiles - the exact
        // same safe, no-join pattern as LsoController::adminIndex() (sum
        // in PHP over an eager-loaded `payments` relation, never a query
        // joining lsos/lso_payments/lso_lots together), so multiple lots
        // or payments on one LSO can never inflate these totals.
        $lsos = Lso::query()->visibleTo($viewer)->with('payments')->get();
        $lsoFullyPaidCount = $lsos->filter(fn (Lso $lso) => $lso->status === Lso::STATUS_FULLY_PAID)->count();
        $lsoCancelledCount = $lsos->filter(fn (Lso $lso) => $lso->status === Lso::STATUS_CANCELLED)->count();

        // "Currently active" = targets whose period covers today - the
        // aggregate is a plain average of each target's own, already-
        // correct achievementPercent() (itself unchanged: confirmed
        // collections only for monetary, fully-paid-within-period only
        // for count), never a new formula. Empty on purpose when nothing
        // is active, rather than a misleading 0%.
        $activeTargets = RmTarget::query()
            ->whereDate('period_start', '<=', now())
            ->whereDate('period_end', '>=', now())
            ->get();

        // "Effective" ministry coverage mirrors StateCorporation's own
        // definition elsewhere (2026-09-28 cascade) - a ministry counts as
        // covered if it has a direct RM, OR any of its state departments
        // does, since that's the primary way RMs get assigned now, not a
        // ministry-wide assignment.
        $ministryTotal = GovernmentEntity::ministries()->count();
        $ministriesWithRm = GovernmentEntity::ministries()
            ->where(fn ($q) => $q->whereNotNull('assigned_rm_id')
                ->orWhereHas('children', fn ($q2) => $q2->whereNotNull('assigned_rm_id')))
            ->count();

        return view('admin.dashboard', [
            // The Head of Execution' approval queue and figures, first thing on their landing page (2026-12-07)
            'approvals' => $jobOrders->canAssign($viewer) ? $jobOrders->approvalSummary() : null,
            // Operations gets the same dashboard as Admin, except it must
            // hide the Nawiri Treasury tile (no route access there) and
            // point the Requisitions tile at its own request form instead
            // of the approval page it can't reach (2026-09-28).
            'isExecutionManager' => $isExecutionManager,
            'userCount' => User::where('role', User::ROLE_RM)->where('is_active', true)->count(),
            'assignedClientCount' => StateCorporation::effectivelyAssigned()->count() + GovernmentEntity::whereNotNull('assigned_rm_id')->count(),
            'unassignedClientCount' => StateCorporation::effectivelyUnassigned()->count() + GovernmentEntity::whereNull('assigned_rm_id')->count(),
            'submissionCount' => Collection::count(),
            'reportCount' => ClientReport::count(),
            // Admins/Office Admins see every pending requisition (theirs to
            // approve); an Operations account sees their own pending
            // requests instead - the tile links to a different page for
            // each (see admin/dashboard.blade.php).
            'requisitionPendingCount' => $isExecutionManager
                ? Requisition::where('requester_id', $viewer->id)->where(fn ($q) => $q->where('transport_status', Requisition::STATUS_PENDING)->orWhere('airtime_status', Requisition::STATUS_PENDING))->count()
                : Requisition::where(fn ($q) => $q->where('transport_status', Requisition::STATUS_PENDING)->orWhere('airtime_status', Requisition::STATUS_PENDING))->count(),
            // Sales, execution and finance pipelines (2026-12-02, the boss): the same figures as the sales pipeline,
            // the execution dashboard and its Finance panel. An opportunity at Closing either becomes a job order
            // (won) or is dropped (any other outcome).
            'pipeline' => $opportunities->stageSummary(Opportunity::query()),
            'jobOrdersAwaitingApproval' => SalesRequest::pending()->where('type', 'job_order')->count(),
            'execution' => $execution->build(['kind' => '', 'manager_id' => '', 'from' => '', 'to' => ''])['totals'],
            'finance' => $finance->totals($finance->orders()),
            'lsoCount' => $lsos->count(),
            'lsoFullyPaidCount' => $lsoFullyPaidCount,
            'lsoInProgressCount' => $lsos->count() - $lsoFullyPaidCount - $lsoCancelledCount,
            'lsoCancelledCount' => $lsoCancelledCount,
            'lsoTotalOriginalMinor' => (int) $lsos->sum('original_amount_minor'),
            'lsoTotalConfirmedMinor' => (int) $lsos->sum(fn (Lso $lso) => $lso->confirmedCollectedMinor()),
            'lsoTotalOutstandingMinor' => (int) $lsos->sum(fn (Lso $lso) => $lso->outstandingMinor()),
            'targetAchievementAverage' => $activeTargets->isNotEmpty()
                ? round($activeTargets->avg(fn (RmTarget $target) => $target->achievementPercent()), 1)
                : null,
            'activeTargetCount' => $activeTargets->count(),
            'activeTargetRmCount' => $activeTargets->pluck('user_id')->unique()->count(),
            'ministryTotal' => $ministryTotal,
            'ministriesWithRm' => $ministriesWithRm,
            'recentAuditLog' => AuditLog::visibleTo($viewer)->with('user')->latest()->limit(10)->get(),
        ]);
    }

    /**
     * Team Accounts: an admin (and the operations roles) see every account; the Head of Sales every RM, and only RMs.
     */
    public function users(): View
    {
        $viewer = auth()->user();

        $users = match (true) {
            $viewer->isHeadOfSales() => User::where('role', User::ROLE_RM)->orderBy('name')->get(),
            default => User::whereIn('role', User::ASSIGNABLE_ROLES)->orderBy('role')->orderBy('name')->get(),
        };

        return view('admin.users', ['users' => $users]);
    }

    public function createUser(): View
    {
        return view('admin.create-user');
    }

    /**
     * An admin creates an account with any role but Admin; anyone else who reaches Team Accounts creates RMs only
     * (the role is forced, not taken from the request).
     */
    public function storeUser(Request $request): RedirectResponse
    {
        $viewer = auth()->user();
        $request->merge([
            'phone_number' => PhoneNumber::normalizeKenyan($request->input('phone_number')),
        ]);

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone_number' => ['required', 'regex:/^254(?:7|1)\d{8}$/', 'unique:users,phone_number'],
            'password' => ['required', Password::min(8)],
        ];

        if ($viewer->isAdmin()) {
            $rules['role'] = ['required', Rule::in(User::ASSIGNABLE_ROLES)];
        }

        $data = $request->validate($rules);

        if (! $viewer->isAdmin()) {
            $data['role'] = User::ROLE_RM;
        }

        $user = User::create([...$data, 'is_active' => true]);

        AuditLog::record('user.created', $user, [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
        ]);

        $roleLabel = $user->roleLabel();

        return redirect()->route('admin.users')->with('status', "{$roleLabel} account created for {$user->name}.");
    }

    public function toggleUser(User $user): RedirectResponse
    {
        $viewer = auth()->user();
        abort_unless($viewer->isAdmin() || $viewer->managesRm($user), 403);

        $user->update(['is_active' => ! $user->is_active]);

        AuditLog::record($user->is_active ? 'user.activated' : 'user.deactivated', $user);

        return back()->with('status', $user->is_active ? "{$user->name} reactivated." : "{$user->name} deactivated.");
    }

    /**
     * Admin-only, permanent. Every foreign key that can point at a user
     * (assigned_rm_id on clients/ministries, rm_id/created_by on client reports, user_id on collections,
     * approved_by on requisitions) is nullOnDelete at the DB level, so
     * deleting the account frees all of it automatically - the one
     * exception is requisitions.requester_id, which cascades: any
     * requisition *they themselves submitted* is deleted along with them,
     * not just unlinked, since "delete entirely" (2026-09-19) means their
     * own request history goes too.
     */
    public function destroyUser(User $user): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        abort_if($user->isAdmin(), 403);

        // An RM's orders outlive their account (2026-11-30): deactivate instead of deleting
        if (Lso::where('user_id', $user->id)->exists() || ServiceOrder::where('user_id', $user->id)->exists()) {
            return back()->with('error', "{$user->name} has LSOs or service orders, so the account can't be deleted. Deactivate it instead.");
        }

        $name = $user->name;
        $role = $user->role;

        AuditLog::record('user.deleted', null, ['name' => $name, 'email' => $user->email, 'role' => $role]);

        $user->delete();

        return redirect()->route('admin.users')->with('status', "{$name} deleted.");
    }

    /**
     * Edit an existing account - the one function the boss asked for to
     * switch an existing account's role without recreating it. Admins can
     * edit anyone's role and details; the Head of Sales an RM's name/
     * email/password only - the role stays admin-only (2026-09-06).
     */
    public function editUser(User $user): View
    {
        $viewer = auth()->user();
        abort_unless($viewer->isAdmin() || $viewer->managesRm($user), 403);

        return view('admin.edit-user', ['editedUser' => $user]);
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        $viewer = auth()->user();
        abort_unless($viewer->isAdmin() || $viewer->managesRm($user), 403);
        $request->merge([
            'phone_number' => PhoneNumber::normalizeKenyan($request->input('phone_number')),
        ]);

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone_number' => ['required', 'regex:/^254(?:7|1)\d{8}$/', Rule::unique('users', 'phone_number')->ignore($user->id)],
            'password' => ['nullable', Password::min(8)],
        ];

        if ($viewer->isAdmin()) {
            $rules['role'] = ['required', Rule::in(User::ASSIGNABLE_ROLES)];
        }

        $data = $request->validate($rules);

        if (empty($data['password'])) {
            unset($data['password']);
        }

        $previousRole = $user->role;
        $user->update($data);

        // Switched away from RM - anything they held as an RM is now a
        // dangling reference to a non-RM account, so free it back up.
        if ($previousRole === User::ROLE_RM && $user->role !== User::ROLE_RM) {
            StateCorporation::where('assigned_rm_id', $user->id)->update(['assigned_rm_id' => null]);
            GovernmentEntity::where('assigned_rm_id', $user->id)->update(['assigned_rm_id' => null]);
        }

        AuditLog::record('user.updated', $user, [
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'previous_role' => $previousRole,
        ]);

        return redirect()->route('admin.users')->with('status', "{$user->name} updated.");
    }

    /**
     * Per-RM performance: their assigned ministry portfolio (see
     * DistributeMinistries) alongside their actual submission activity, so
     * the boss can see who's covering what and how active they are.
     * Scoped to real (non-demo) accounts only - demo accounts don't
     * carry a meaningful "performance."
     */
    public function rmPerformance(): View
    {
        $rms = User::visibleRmsFor(auth()->user())->orderBy('name')->get()
            ->map(function (User $rm) {
                $submissions = Collection::where('user_id', $rm->id);

                // Lot 2 (Disposal) has no Lso of its own to report through
                // admin.lsos.index (that list is scoped to Lot 1 orders),
                // so this is currently the only Finance-facing place its
                // contract-priced revenue is visible at all. Only priced
                // lots are summed (SQL SUM ignores NULLs) - unpriced ones
                // (unmapped category or incompatible unit) are counted
                // separately rather than silently read as KES 0.
                $lot2Lots = LsoLot::whereHas('collection', fn ($q) => $q->where('user_id', $rm->id)->where('lot', WasteCategories::LOT_DISPOSAL));

                // Pending vs confirmed are kept strictly separate - pending
                // (self-reported, never verified by Finance) must never be
                // folded into a revenue total alongside confirmed money, and
                // only confirmed revenue can ever produce RM commission.
                $lot2PendingRevenueMinor = (int) (clone $lot2Lots)->where('status', LsoLot::STATUS_PENDING)->sum('expected_revenue_minor');
                $lot2ConfirmedRevenueMinor = (int) (clone $lot2Lots)->where('status', LsoLot::STATUS_CONFIRMED)->sum('confirmed_revenue_minor');
                $lot2UnpricedCount = (clone $lot2Lots)->where('status', LsoLot::STATUS_PENDING)->whereNull('expected_revenue_minor')->count();

                // 10% of Westport's own confirmed amount (see
                // RmCommissionService), from BOTH Lot 1 (LsoPayment) and
                // Lot 2 (LsoLot) - same 10% policy, two different confirmed-
                // revenue sources. Summed per confirmed record, same as the
                // RM's own dashboard figure, so the two never disagree.
                $lot1CommissionMinor = LsoPayment::where('status', LsoPayment::STATUS_CONFIRMED)
                    ->whereHas('lso', fn ($q) => $q->where('user_id', $rm->id))
                    ->get()
                    ->sum(fn (LsoPayment $payment) => $payment->rmCommissionMinor());

                $lot2CommissionMinor = (clone $lot2Lots)->where('status', LsoLot::STATUS_CONFIRMED)
                    ->get()
                    ->sum(fn (LsoLot $lot) => $lot->rmCommissionMinor());

                return [
                    'rm' => $rm,
                    'ministries' => $rm->assignedMinistries()->orderBy('name')->pluck('name'),
                    'totalSubmissions' => (clone $submissions)->count(),
                    'submissionsThisMonth' => (clone $submissions)
                        ->whereMonth('collection_date', now()->month)
                        ->whereYear('collection_date', now()->year)
                        ->count(),
                    'lastSubmissionAt' => (clone $submissions)->max('collection_date'),
                    'lot2PendingRevenueMinor' => $lot2PendingRevenueMinor,
                    'lot2ConfirmedRevenueMinor' => $lot2ConfirmedRevenueMinor,
                    'lot2UnpricedCount' => $lot2UnpricedCount,
                    'commissionMinor' => $lot1CommissionMinor + $lot2CommissionMinor,
                ];
            });

        return view('admin.rm-performance', ['rms' => $rms]);
    }

    /**
     * Manual RM assignment for both portfolios that carry an
     * `assigned_rm_id` - ministries (previously only settable via the
     * ministries:distribute CLI script) and clients (previously not
     * settable at all), plus state departments and institutions.
     */
    public function assignRms(Request $request): View
    {
        $viewer = auth()->user();

        $view = $request->string('view')->toString();
        $view = in_array($view, ['ministries', 'state-departments', 'institutions', 'clients'], true) ? $view : 'ministries';

        $rms = User::visibleRmsFor($viewer)->orderBy('name')->get();

        if ($view === 'clients') {
            $search = $request->string('q')->toString() ?: null;
            $status = $request->string('status')->toString();
            $status = in_array($status, ['assigned', 'unassigned'], true) ? $status : null;

            // No pagination here (2026-09-19) - clients were reported
            // "missing" that were really just sitting beyond page 1. The
            // full list fits comfortably in one page; search still narrows
            // it down when useful.
            $clients = StateCorporation::query()
                ->visibleTo($viewer)
                ->with(['assignedRm', 'ministry.parent.assignedRm', 'ministry.assignedRm'])
                ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
                ->when($status === 'assigned', fn ($q) => $q->effectivelyAssigned())
                ->when($status === 'unassigned', fn ($q) => $q->effectivelyUnassigned())
                ->orderBy('name')
                ->get();

            return view('admin.assign-rms', [
                'view' => $view,
                'rms' => $rms,
                'clients' => $clients,
                'search' => $search,
                'status' => $status,
                'stateDepartmentOptions' => GovernmentEntity::where('level', GovernmentEntity::LEVEL_STATE_DEPARTMENT)
                    ->visibleTo($viewer)
                    ->orderBy('name')
                    ->get(['id', 'name']),
            ]);
        }

        // Institutions (2026-12-02): the government bodies under a state department, each its own account
        if ($view === 'institutions') {
            $search = $request->string('q')->toString() ?: null;
            $status = in_array($request->string('status')->toString(), ['assigned', 'unassigned'], true) ? $request->string('status')->toString() : null;

            return view('admin.assign-rms', [
                'view' => $view,
                'rms' => $rms,
                'institutions' => GovernmentEntity::where('level', GovernmentEntity::LEVEL_INSTITUTION)->visibleTo($viewer)
                    ->with(['assignedRm', 'parent'])
                    ->when($search, fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
                    ->when($status === 'assigned', fn ($q) => $q->whereNotNull('assigned_rm_id'))
                    ->when($status === 'unassigned', fn ($q) => $q->whereNull('assigned_rm_id'))
                    ->orderBy('name')->get(),
                'search' => $search,
                'status' => $status,
            ]);
        }

        if ($view === 'state-departments') {
            $stateDepartments = GovernmentEntity::where('level', GovernmentEntity::LEVEL_STATE_DEPARTMENT)
                ->visibleTo($viewer)
                ->orderBy('id')
                ->with(['assignedRm', 'parent'])
                ->get();

            return view('admin.assign-rms', [
                'view' => $view,
                'rms' => $rms,
                'stateDepartments' => $stateDepartments,
            ]);
        }

        $ministries = GovernmentEntity::ministries()->visibleTo($viewer)->orderBy('id')->with('assignedRm')->get();

        return view('admin.assign-rms', [
            'view' => $view,
            'rms' => $rms,
            'ministries' => $ministries,
        ]);
    }

    /**
     * Assigns (or, if the ministry already has one, reassigns/shifts) one
     * ministry to one RM - a plain overwrite, since a dropdown selection
     * naturally replaces whatever was there before. No longer touches
     * client assignment at all (2026-09-28, per the boss - client
     * assignment now comes only from a state department, or a manual
     * override); this stays purely for scoping which ministries an RM
     * sees on their own collection-entry form (User::assignedMinistries()).
     */
    public function assignMinistryRm(Request $request, GovernmentEntity $ministry): RedirectResponse
    {
        abort_unless($ministry->level === GovernmentEntity::LEVEL_MINISTRY, 404);

        $viewer = auth()->user();
        abort_unless(GovernmentEntity::whereKey($ministry->id)->visibleTo($viewer)->exists(), 403);

        $data = $request->validate([
            'assigned_rm_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $previousRm = $ministry->assignedRm?->name;
        $newRm = $data['assigned_rm_id'] ? User::visibleRmsFor($viewer)->find($data['assigned_rm_id']) : null;
        abort_if($data['assigned_rm_id'] && ! $newRm, 403);

        $ministry->update(['assigned_rm_id' => $newRm?->id]);

        AuditLog::record('ministry.rm_assigned', $ministry, [
            'ministry' => $ministry->name,
            'previous_rm' => $previousRm,
            'new_rm' => $newRm?->name,
        ]);

        return back()->with('status', $newRm
            ? "{$ministry->name} assigned to {$newRm->name}."
            : "{$ministry->name} unassigned.");
    }

    /**
     * Same shift/reassign behaviour as assignMinistryRm, one level down
     * (2026-09-28, per the boss - a ministry can have several state
     * departments split across different RMs, finer than a ministry-wide
     * assignment, and this is now the only way an RM gets a portfolio of
     * clients other than a manual per-client override). Every client
     * under this department - assigned straight to it, or to one of its
     * institutions - starts showing this RM immediately, live, via
     * StateCorporation::effectiveAssignedRm(); nothing is written onto
     * the client rows themselves, so a later reassignment here instantly
     * moves them all again with nothing to fall out of sync.
     */
    public function assignStateDepartmentRm(Request $request, GovernmentEntity $stateDepartment): RedirectResponse
    {
        abort_unless($stateDepartment->level === GovernmentEntity::LEVEL_STATE_DEPARTMENT, 404);

        $viewer = auth()->user();
        abort_unless(GovernmentEntity::whereKey($stateDepartment->id)->visibleTo($viewer)->exists(), 403);

        $data = $request->validate([
            'assigned_rm_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $previousRm = $stateDepartment->assignedRm?->name;
        $requestedId = $data['assigned_rm_id'] ?? null;
        $newRm = $requestedId
            ? User::visibleRmsFor($viewer)->find($requestedId)
            : null;
        abort_if($requestedId && ! $newRm, 403);

        $stateDepartment->update(['assigned_rm_id' => $newRm?->id]);

        $institutionIds = GovernmentEntity::where('parent_id', $stateDepartment->id)
            ->where('level', GovernmentEntity::LEVEL_INSTITUTION)
            ->pluck('id');

        $clientCount = StateCorporation::where('ministry_id', $stateDepartment->id)
            ->orWhereIn('ministry_id', $institutionIds)
            ->count();

        AuditLog::record('state_department.rm_assigned', $stateDepartment, [
            'state_department' => $stateDepartment->name,
            'previous_rm' => $previousRm,
            'new_rm' => $newRm?->name,
            'clients_under_it' => $clientCount,
        ]);

        return back()->with('status', $newRm
            ? "{$stateDepartment->name} assigned to {$newRm->name} ({$clientCount} client(s) under it now show them)."
            : "{$stateDepartment->name} unassigned.");
    }

    /**
     * Assigns one institution (a government body under a state department) to an RM (2026-12-02):
     * institutions are accounts of their own, and until now had no way to get an RM.
     */
    public function assignInstitutionRm(Request $request, GovernmentEntity $institution): RedirectResponse
    {
        abort_unless($institution->level === GovernmentEntity::LEVEL_INSTITUTION, 404);

        $viewer = auth()->user();
        abort_unless(GovernmentEntity::whereKey($institution->id)->visibleTo($viewer)->exists(), 403);

        $data = $request->validate(['assigned_rm_id' => ['nullable', 'integer', 'exists:users,id']]);
        $requestedId = $data['assigned_rm_id'] ?? null;
        $newRm = $requestedId
            ? User::visibleRmsFor($viewer)->find($requestedId)
            : null;
        abort_if($requestedId && ! $newRm, 403);

        $previousRm = $institution->assignedRm?->name;
        $institution->update(['assigned_rm_id' => $newRm?->id]);

        AuditLog::record('government_body.rm_assigned', $institution, [
            'client' => $institution->name,
            'previous_rm' => $previousRm,
            'new_rm' => $newRm?->name,
        ]);

        return back()->with('status', $newRm ? "{$institution->name} assigned to {$newRm->name}." : "{$institution->name} unassigned.");
    }

    /**
     * The RM's on-the-ground contact at a state department - name and
     * phone number, admin-only (2026-09-28, per the boss). Shown to the
     * RM(s) assigned to that department on their own dashboard.
     */
    public function updateStateDepartmentContact(Request $request, GovernmentEntity $stateDepartment): RedirectResponse
    {
        abort_unless(auth()->user()->canManageStateDepartmentContacts(), 403);
        abort_unless($stateDepartment->level === GovernmentEntity::LEVEL_STATE_DEPARTMENT, 404);

        $data = $request->validate([
            'contact_person_name' => ['nullable', 'string', 'max:255'],
            'contact_person_phone' => ['nullable', 'string', 'max:50'],
        ]);

        $stateDepartment->update([
            'contact_person_name' => $data['contact_person_name'] ?: null,
            'contact_person_phone' => $data['contact_person_phone'] ? PhoneNumber::normalizeKenyan($data['contact_person_phone']) : null,
        ]);

        AuditLog::record('state_department.contact_updated', $stateDepartment, [
            'state_department' => $stateDepartment->name,
            'contact_person_name' => $stateDepartment->contact_person_name,
            'contact_person_phone' => $stateDepartment->contact_person_phone,
        ]);

        return back()->with('status', "Contact person for {$stateDepartment->name} updated.");
    }

    /**
     * A client's CEO name - admin-only (2026-09-28, per the boss). Not
     * sourced from Executive Order No. 1 of 2025 (it only lists Principal
     * Secretaries per state department, not institution CEOs), so this is
     * plain manual entry, filled in over time.
     */
    /**
     * There was previously no way to add a client to the register at all -
     * the 900+ existing rows all came from a one-off data import (see
     * ImportStateCorporations), never from the app itself. Admin-only,
     * same tier as updateClientCeo()/distributeClients() - this mutates
     * the shared master register, not just "who covers this client" (see
     * assignClientRm()).
     */
    public function storeClient(Request $request): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:state_corporations,name'],
            'classification' => ['required', 'string', Rule::in([
                'State Corporation', 'TVET Institution', 'Public University', 'County Government',
                'Government Department', 'Constitutional Commission', 'Independent Office',
                'Judiciary', 'Legislature', 'Private Company',
            ])],
            'ministry_id' => ['nullable', 'integer', 'exists:government_entities,id'],
            'assigned_rm_id' => ['nullable', 'integer', 'exists:users,id'],
            'ceo_name' => ['nullable', 'string', 'max:255'],
        ]);

        $viewer = auth()->user();
        $requestedRmId = $data['assigned_rm_id'] ?? null;
        $rm = $requestedRmId ? User::visibleRmsFor($viewer)->find($requestedRmId) : null;
        abort_if($requestedRmId && ! $rm, 403);

        $client = StateCorporation::create([
            'name' => $data['name'],
            'classification' => $data['classification'],
            'ministry_id' => $data['ministry_id'] ?? null,
            'assigned_rm_id' => $rm?->id,
            'ceo_name' => $data['ceo_name'] ?? null,
            // Phase 1 is specifically the original pilot-client cohort
            // named in the boss's screenshot (see ImportStateCorporations'
            // docblock) - any client added here afterward is, by
            // definition, not one of those, so Phase 2 ("everything else")
            // is the only correct default, not an arbitrary one.
            'phase' => StateCorporation::PHASE_TWO,
        ]);

        AuditLog::record('client.created', $client, [
            'client' => $client->name,
            'classification' => $client->classification,
            'assigned_rm' => $rm?->name,
        ]);

        return redirect()->route('admin.assign-rms', ['view' => 'clients'])
            ->with('status', "{$client->name} added".($rm ? " and assigned to {$rm->name}." : '.'));
    }

    /**
     * Admin-only, and refuses to delete a client with any real activity
     * against it (collections, LSOs, or engagement reports) - a wrong/
     * duplicate client added by mistake should be removable, but silently
     * cascading away historical financial/engagement records (or orphaning
     * them, depending on the relation) is never acceptable. There is no
     * override for this - the fix for "this client has real history but is
     * still wrong" is correcting its name/fields, not deleting it.
     */
    public function destroyClient(StateCorporation $stateCorporation): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $activityCount = $stateCorporation->collections()->count()
            + $stateCorporation->lsos()->count()
            + $stateCorporation->reports()->count();

        if ($activityCount > 0) {
            return back()->with('error', "{$stateCorporation->name} has recorded activity (collections, LSOs, or reports) and cannot be deleted. Correct its details instead, or contact the boss if it genuinely needs removing.");
        }

        $name = $stateCorporation->name;
        AuditLog::record('client.deleted', null, ['client' => $name]);
        $stateCorporation->forceDelete();

        return redirect()->route('admin.assign-rms', ['view' => 'clients'])->with('status', "{$name} deleted.");
    }

    public function updateClientCeo(Request $request, StateCorporation $stateCorporation): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $data = $request->validate([
            'ceo_name' => ['nullable', 'string', 'max:255'],
        ]);

        $stateCorporation->update(['ceo_name' => $data['ceo_name'] ?: null]);

        AuditLog::record('client.ceo_updated', $stateCorporation, [
            'client' => $stateCorporation->name,
            'ceo_name' => $stateCorporation->ceo_name,
        ]);

        return back()->with('status', "CEO for {$stateCorporation->name} updated.");
    }

    /**
     * Same shift/reassign behaviour as assignMinistryRm, for clients
     * (state corporations, counties, polytechnics, etc.) - the boss
     * specifically asked for clients to be assignable "directly" here,
     * distinct from the ministries' bulk auto-distribute below.
     */
    public function assignClientRm(Request $request, StateCorporation $stateCorporation): RedirectResponse
    {
        $viewer = auth()->user();
        abort_unless(StateCorporation::whereKey($stateCorporation->id)->visibleTo($viewer)->exists(), 403);

        $data = $request->validate([
            'assigned_rm_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $previousRm = $stateCorporation->assignedRm?->name;
        $requestedId = $data['assigned_rm_id'] ?? null;
        $newRm = $requestedId
            ? User::visibleRmsFor($viewer)->find($requestedId)
            : null;
        abort_if($requestedId && ! $newRm, 403);

        $stateCorporation->update(['assigned_rm_id' => $newRm?->id]);

        AuditLog::record('client.rm_assigned', $stateCorporation, [
            'client' => $stateCorporation->name,
            'previous_rm' => $previousRm,
            'new_rm' => $newRm?->name,
        ]);

        return back()->with('status', $newRm
            ? "{$stateCorporation->name} assigned to {$newRm->name}."
            : "{$stateCorporation->name} unassigned.");
    }

    /**
     * Brings the ministries:distribute script into the admin UI, per the
     * boss's request - re-runs the exact same round-robin logic (delegated
     * to the Artisan command, so there's one source of truth) rather than
     * duplicating it here. This recomputes every ministry's assignment
     * from scratch, overwriting any manual assignments made above.
     */
    public function distributeMinistries(): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $exitCode = Artisan::call('ministries:distribute');

        if ($exitCode !== 0) {
            $lastLine = collect(explode("\n", trim(Artisan::output())))->filter()->last();

            return redirect()->route('admin.assign-rms')
                ->with('error', 'Distribution failed: '.($lastLine ?: 'see the server log for details.'));
        }

        AuditLog::record('ministries.distributed');

        return redirect()->route('admin.assign-rms')->with('status', 'Ministries re-distributed across RMs.');
    }

    /**
     * Brings clients:rebalance into the admin UI - the Clients tab's own
     * "Distribute Automatically", matching the Ministries tab (2026-09-07,
     * the boss asked for this to be visible there too). Admin-only, same
     * as the ministries version: it recomputes across every RM system-wide.
     */
    public function distributeClients(): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403);

        $exitCode = Artisan::call('clients:rebalance');

        if ($exitCode !== 0) {
            $lastLine = collect(explode("\n", trim(Artisan::output())))->filter()->last();

            return redirect()->route('admin.assign-rms', ['view' => 'clients'])
                ->with('error', 'Distribution failed: '.($lastLine ?: 'see the server log for details.'));
        }

        AuditLog::record('clients.distributed');

        return redirect()->route('admin.assign-rms', ['view' => 'clients'])->with('status', 'Clients re-distributed across RMs.');
    }

    /**
     * The audit log, filtered by action and by who did it.
     */
    public function auditLog(Request $request): View
    {
        $viewer = auth()->user();

        $filters = [
            'action' => $request->string('action')->toString() ?: null,
            'user_id' => $request->string('user_id')->toString() ?: null,
        ];

        $entries = AuditLog::visibleTo($viewer)
            ->with('user')
            ->when($filters['action'], fn ($q, $v) => $q->where('action', $v))
            ->when($filters['user_id'], fn ($q, $v) => $q->where('user_id', $v))
            ->latest()
            ->paginate(30)
            ->withQueryString();

        $who = User::whereIn('role', [...User::ASSIGNABLE_ROLES, User::ROLE_ADMIN]);

        return view('admin.audit-log', [
            'entries' => $entries,
            'filters' => $filters,
            'actions' => AuditLog::visibleTo($viewer)->distinct()->orderBy('action')->pluck('action'),
            'rms' => $who->orderBy('name')->get(),
        ]);
    }
}
