<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'phone_number', 'password', 'role', 'is_active', 'supervisor_id', 'acting_supervisor', 'profile_photo_path'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_RM = 'rm';

    public const ROLE_SUPERVISOR = 'supervisor';

    /**
     * A staff role originally focused on Requisitions only (2026-09-19):
     * can approve/decline/pay RM and Supervisor requests, and can submit
     * their own - but their own request needs a Supervisor's (or Admin's)
     * approval, never another Office Admin's, since office admins have no
     * oversight authority over each other. Also manages Nawiri Treasury.
     * Widened (2026-09-28) to the rest of /admin too - clients, ministries,
     * state departments, RM performance, assign-rms, team accounts, audit
     * log - same breadth as ROLE_EXECUTION_MANAGER, but on top of Requisitions and
     * Treasury rather than instead of them.
     */
    public const ROLE_OFFICE_ADMIN = 'office_admin';

    /**
     * Execution Manager (2026-11-30, the boss: replaces the Operations role, same accounts and access). Was the
     * narrower sibling of Office Admin (2026-09-28, per the boss,
     * first account is Josephine Kimani): the same run of the rest of
     * /admin - clients, ministries, state departments, RM performance,
     * assign-rms, team accounts, audit log - but deliberately excluded
     * from Requisitions/Facilitation (canApproveRequisitions() /
     * canPayRequisitions() / canEditRequisitions() all omit this role) and
     * from Nawiri Treasury (route stays role:admin,office_admin only).
     */
    public const ROLE_EXECUTION_MANAGER = 'execution_manager';

    /**
     * Head of Sales (2026-11-30, the same role as Agent 360's): every supervisor reports to them, and through them
     * every RM; the final approver of job orders, closings and deletions. Sales only (the boss, 2026-11-30): the
     * pipeline, reviews, approvals and the sales dashboard, with no admin functions (no accounts, allocation, audit
     * log, finance or execution).
     */
    public const ROLE_HEAD_OF_SALES = 'head_of_sales';

    /**
     * Head of Execution (2026-11-30): over the Execution Managers and every job order in execution.
     */
    public const ROLE_HEAD_OF_OPERATIONS = 'head_of_operations';

    /**
     * Sales Admin (2026-12-07, the boss; Josephine Kimani): every job order an RM sends comes to them first. They check
     * it is complete, then pass it to the Head of Sales or return it to the RM. Sees sales like the Head of Sales.
     */
    public const ROLE_SALES_ADMIN = 'sales_admin';

    /**
     * Execution Admin (2026-12-07, the boss; Joy Gathoni): once the Head of Execution approves a job order, they assign
     * its Execution Manager. Sees execution like the Head of Execution, with an Execution Manager's admin access.
     */
    public const ROLE_EXECUTION_ADMIN = 'execution_admin';

    /**
     * Senior Finance Officer (2026-12-10; Irene Wanjiko): sees everything in sales and execution, read only. They open
     * every opportunity, job order, approval, plan and document, and decide, assign or record nothing.
     */
    public const ROLE_FINANCE_OFFICER = 'finance_officer';

    /**
     * Every role and its name on screen.
     *
     * @var array<string, string>
     */
    public const ROLE_LABELS = [
        self::ROLE_ADMIN => 'Admin',
        self::ROLE_HEAD_OF_SALES => 'Head of Sales',
        self::ROLE_SUPERVISOR => 'Supervisor',
        self::ROLE_RM => 'RM',
        self::ROLE_SALES_ADMIN => 'Sales Admin',
        // Shown as Head of Execution since 2026-12-07 (the boss); the role key is unchanged
        self::ROLE_HEAD_OF_OPERATIONS => 'Head of Execution',
        self::ROLE_EXECUTION_ADMIN => 'Execution Admin',
        self::ROLE_EXECUTION_MANAGER => 'Execution Manager',
        self::ROLE_OFFICE_ADMIN => 'Office Admin',
        self::ROLE_FINANCE_OFFICER => 'Senior Finance Officer',
    ];

    /**
     * Roles an admin can give an account (every role but Admin).
     *
     * @var list<string>
     */
    public const ASSIGNABLE_ROLES = [
        self::ROLE_RM, self::ROLE_SUPERVISOR, self::ROLE_SALES_ADMIN, self::ROLE_HEAD_OF_SALES,
        self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN, self::ROLE_EXECUTION_MANAGER, self::ROLE_OFFICE_ADMIN,
        self::ROLE_FINANCE_OFFICER,
    ];

    /**
     * Demo accounts (DemoDataSeeder) all share this domain - excluded
     * rather than requiring a specific real domain like @amacplc.com, so
     * a real RM onboarded with any working email (e.g. a personal Gmail
     * address) is still picked up everywhere assignable RMs are listed.
     */
    private const DEMO_EMAIL_DOMAIN = '@demo.amac-circular.local';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'acting_supervisor' => 'boolean',
        ];
    }

    /**
     * Served through a Laravel route rather than the public/storage
     * symlink - the production webserver (OpenLiteSpeed/CyberPanel)
     * doesn't follow that symlink for static files without a server-level
     * config change, which would touch every site on the box. Streaming
     * it through PHP sidesteps that entirely.
     */
    public function profilePhotoUrl(): ?string
    {
        return $this->profile_photo_path ? route('photos.show', ['path' => $this->profile_photo_path]) : null;
    }

    public function initials(): string
    {
        return collect(explode(' ', $this->name))->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->implode('');
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    public function assignedMinistries(): HasMany
    {
        return $this->hasMany(GovernmentEntity::class, 'assigned_rm_id')->where('level', GovernmentEntity::LEVEL_MINISTRY);
    }

    /**
     * The state department(s) an RM is assigned directly (2026-09-28, per
     * the boss - finer-grained than assignedMinistries(), since one
     * ministry can have several departments split across different RMs).
     * Surfaced on the RM's own dashboard alongside its contact person, so
     * they know who to reach out to in that department.
     */
    public function assignedStateDepartments(): HasMany
    {
        return $this->hasMany(GovernmentEntity::class, 'assigned_rm_id')->where('level', GovernmentEntity::LEVEL_STATE_DEPARTMENT);
    }

    /**
     * Clients this RM has a manual override for (Assign RMs -> Clients) -
     * not their full portfolio. For "every client this RM actually
     * covers right now", including ones that come from a state
     * department assignment, use effectiveStateCorporations() instead.
     */
    public function assignedStateCorporations(): HasMany
    {
        return $this->hasMany(StateCorporation::class, 'assigned_rm_id');
    }

    /**
     * This RM's full live client portfolio (2026-09-28, per the boss) -
     * a manual override, or every client under a state department
     * they're assigned to. Query-based rather than a relation since it
     * spans two different join paths; use ->count() where only the
     * number is needed.
     */
    public function effectiveStateCorporations(): Builder
    {
        return StateCorporation::assignedToRm($this->id);
    }

    public function requisitions(): HasMany
    {
        return $this->hasMany(Requisition::class, 'requester_id');
    }

    public function lsos(): HasMany
    {
        return $this->hasMany(Lso::class);
    }

    public function rmTargets(): HasMany
    {
        return $this->hasMany(RmTarget::class);
    }

    /**
     * The supervisor an RM reports to (2026-09-06: each RM now belongs to
     * exactly one supervisor, who does that RM's client reporting).
     */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supervisor_id');
    }

    /**
     * The RMs under this supervisor. Only meaningful for a supervisor
     * account - an RM's own `rms()` is always empty.
     */
    /**
     * Job orders given to this Execution Manager.
     */
    public function executionJobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class, 'execution_manager_id');
    }

    public function rms(): HasMany
    {
        return $this->hasMany(self::class, 'supervisor_id');
    }

    /**
     * RMs with no supervisor at all (2026-09-19: this happens whenever an
     * RM's supervisor is converted to a different role - updateUser()
     * correctly frees the RM rather than leaving them reporting to a
     * non-supervisor, but that RM's clients/ministries would then be
     * invisible to *every* supervisor's visibleTo() scope forever, since
     * they belong to nobody's team. StateCorporation/GovernmentEntity
     * scopeVisibleTo() treat these the same as unassigned - visible to
     * any supervisor - so nothing gets silently orphaned out of view.
     */
    public function scopeOrphanedRms($query)
    {
        return $query->where('role', self::ROLE_RM)->whereNull('supervisor_id');
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isRm(): bool
    {
        return $this->role === self::ROLE_RM;
    }

    public function isSupervisor(): bool
    {
        return $this->role === self::ROLE_SUPERVISOR;
    }

    public function isOfficeAdmin(): bool
    {
        return $this->role === self::ROLE_OFFICE_ADMIN;
    }

    public function isExecutionManager(): bool
    {
        return $this->role === self::ROLE_EXECUTION_MANAGER;
    }

    public function isHeadOfSales(): bool
    {
        return $this->role === self::ROLE_HEAD_OF_SALES;
    }

    public function isHeadOfOperations(): bool
    {
        return $this->role === self::ROLE_HEAD_OF_OPERATIONS;
    }

    /**
     * Acting supervisor for every RM (2026-12-07, the boss: the Head of Sales, while supervisors are being replaced).
     * They do all of a supervisor's work, for all RMs, alongside their own role. An admin switches it in Team Accounts.
     */
    public function isActingSupervisor(): bool
    {
        return (bool) $this->acting_supervisor && $this->is_active && ! $this->isSupervisor();
    }

    /**
     * Does supervisors' work: a supervisor, or an acting supervisor.
     */
    public function doesSupervisorWork(): bool
    {
        return $this->isSupervisor() || $this->isActingSupervisor();
    }

    /**
     * Supervises this RM: their own supervisor, or an acting supervisor (every RM).
     */
    public function supervisesRm(User $rm): bool
    {
        return $rm->isRm() && ($this->isActingSupervisor() || ($this->isSupervisor() && $rm->supervisor_id === $this->id));
    }

    public function isSalesAdmin(): bool
    {
        return $this->role === self::ROLE_SALES_ADMIN;
    }

    public function isExecutionAdmin(): bool
    {
        return $this->role === self::ROLE_EXECUTION_ADMIN;
    }

    public function isFinanceOfficer(): bool
    {
        return $this->role === self::ROLE_FINANCE_OFFICER;
    }

    /**
     * Sees every sales request, opportunity and the sales dashboard: admins, the Head of Sales, the Sales Admin and the
     * Senior Finance Officer (read only).
     */
    public function seesAllSales(): bool
    {
        return $this->isAdmin() || $this->isHeadOfSales() || $this->isSalesAdmin() || $this->isFinanceOfficer();
    }

    /**
     * Staff who run the admin area without approving money: the heads and Execution Managers. Their own
     * requisitions need an Office Admin, like Operations' did.
     */
    public function isManagementStaff(): bool
    {
        return in_array($this->role, [self::ROLE_EXECUTION_MANAGER, self::ROLE_HEAD_OF_SALES, self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN], true);
    }

    /**
     * The Head of Sales every supervisor reports to (2026-11-30): the active one, the first if there are several.
     */
    public static function headOfSales(): ?self
    {
        return once(fn () => self::where('role', self::ROLE_HEAD_OF_SALES)->where('is_active', true)->orderBy('id')->first());
    }

    public function roleLabel(): string
    {
        return self::ROLE_LABELS[$this->role] ?? ucfirst((string) $this->role);
    }

    public function canPayRequisitions(): bool
    {
        return $this->isOfficeAdmin();
    }

    /**
     * Per-request Pay authorization (2026-09-25) - Office Admin can pay
     * anyone's approved request except their own, same self-exclusion
     * already applied to approval via canApproveRequisition(). Without
     * this, Pay only checked the role, so an Office Admin who submitted
     * their own request could approve-and-pay themselves once a
     * supervisor/admin approved it - a gap the boss asked to close.
     */
    public function canPayRequisition(Requisition $requisition): bool
    {
        // RMs are paid from Agent 360 once that is switched on (AGENT360_PAYMENTS)
        if (! $this->canPayRequisitions() || config('services.agent360.payments')) {
            return false;
        }

        return $requisition->requester_id !== $this->id;
    }

    /**
     * Supervisors get the same admin-area access as admins (per the boss's
     * decision, 2026-09-05) - a distinct role so their actions are their
     * own in the audit log, rather than everyone sharing the admin login.
     * Office Admins are deliberately excluded - see the ROLE_OFFICE_ADMIN
     * docblock.
     */
    public function canAccessAdminArea(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_SUPERVISOR, self::ROLE_EXECUTION_MANAGER, self::ROLE_OFFICE_ADMIN, self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN], true) || $this->isActingSupervisor();
    }

    /**
     * Who can reach the requisitions approval page/actions at all - admins
     * and supervisors (as before), plus Office Admins now (2026-09-19).
     * Whether they can approve one specific request is a narrower question
     * - see canApproveRequisition() below.
     */
    public function canApproveRequisitions(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_SUPERVISOR, self::ROLE_OFFICE_ADMIN], true) || $this->isActingSupervisor();
    }

    /**
     * Who can correct a requisition's own submitted details (institution,
     * working day, recipient number(s), requested amounts) after the fact
     * - added 2026-09-24 so mistakes (a mistyped date, wrong institution)
     * don't need a direct database fix every time. Deliberately does NOT
     * cover approval/payment state - those stay governed by
     * Approve/Decline/Pay so the audit trail and Nawiri payment ledger
     * stay consistent. Broader than canPayRequisitions() (admin +
     * Office Admin, not Office Admin only) - correcting a typo isn't
     * moving money, so admins keep this even though Pay is now
     * Office-Admin-only.
     */
    public function canEditRequisitions(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_OFFICE_ADMIN], true);
    }

    /**
     * Who can allocate RMs (2026-11-03): supervisor areas, the allocation rules check, balancing a team and moving
     * RMs between supervisors. Operations included - the operator does the allocating herself.
     */
    public function canAllocateRms(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_OFFICE_ADMIN, self::ROLE_EXECUTION_MANAGER, self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN], true);
    }

    /**
     * Who can set a state department's contact person (name + phone) on
     * Assign RMs -> State Departments - widened from admin-only
     * (2026-09-28, per the boss) to Office Admin and Operations too.
     * Deliberately does NOT extend to client CEO names, which stay
     * admin-only per an earlier explicit instruction.
     */
    public function canManageStateDepartmentContacts(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_OFFICE_ADMIN, self::ROLE_EXECUTION_MANAGER, self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN], true);
    }

    /**
     * Per-request approval authorization (2026-09-19, tightened
     * 2026-09-28) - the single source of truth used by both
     * RequisitionController (to authorize the action) and the admin/
     * public requisition views (to decide whether to show the Approve/
     * Decline buttons for that row). Admins are unrestricted, including
     * approving their own - same as everywhere else in the app.
     * Supervisors and Office Admins can approve anyone's request except
     * their own - except an Office Admin's or an Operations account's
     * request, which needs a full Admin or an Office Admin (2026-10-05,
     * so Office Admins can approve each other's and Operations' requests
     * - still never their own). A Supervisor doesn't oversee either role,
     * so stays excluded.
     */
    public function canApproveRequisition(Requisition $requisition): bool
    {
        if (! $this->canApproveRequisitions()) {
            return false;
        }

        if ($this->isAdmin()) {
            return true;
        }

        if ($requisition->requester_id === $this->id) {
            return false;
        }

        if ($requisition->requester?->isOfficeAdmin() || $requisition->requester?->isManagementStaff()) {
            return $this->isOfficeAdmin();
        }

        return true;
    }

    /**
     * Who can confirm/reject a recorded LSO payment - the same role set
     * as canApproveRequisitions() (admin, supervisor, office admin), since
     * this is the equivalent "someone other than the person who recorded
     * it verifies it" step, just for money coming in rather than going
     * out. Operations is deliberately excluded, same as Requisitions'
     * approval group.
     */
    public function canManageLsoFinance(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_SUPERVISOR, self::ROLE_OFFICE_ADMIN], true) || $this->isActingSupervisor();
    }

    /**
     * A recorded LSO payment can't be confirmed/rejected by the RM who
     * recorded the underlying LSO - mirrors canPayRequisition()'s
     * self-exclusion.
     */
    public function canConfirmLsoPayment(LsoPayment $payment): bool
    {
        if (! $this->canManageLsoFinance()) {
            return false;
        }

        return $payment->lso !== null && $payment->lso->user_id !== $this->id;
    }

    /**
     * Same self-exclusion rule as canConfirmLsoPayment(), applied to a Lot
     * 2 collection instead: the RM who recorded it can't confirm their own
     * Westport-earned revenue figure.
     */
    public function canConfirmLsoLot(LsoLot $lsoLot): bool
    {
        if (! $this->canManageLsoFinance()) {
            return false;
        }

        return $lsoLot->collection !== null && $lsoLot->collection->user_id !== $this->id;
    }

    /**
     * RM targets are a finance-policy action, so this is deliberately
     * narrower than canManageLsoFinance() - admin and office admin only,
     * same tier as Nawiri Treasury, not supervisor/operations.
     */
    public function canManageRmTargets(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_OFFICE_ADMIN], true);
    }

    /**
     * Where this account lands after login and what the nav's primary
     * button points to - centralized here since it now differs per role
     * (Office Admin has no use for the full admin dashboard, only
     * Requisitions).
     */
    public function homeRouteName(): string
    {
        return match ($this->role) {
            self::ROLE_ADMIN, self::ROLE_SUPERVISOR, self::ROLE_EXECUTION_MANAGER, self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN => 'admin.dashboard',
            self::ROLE_HEAD_OF_SALES => 'sales.dashboard',
            self::ROLE_SALES_ADMIN => 'approvals.index',
            self::ROLE_OFFICE_ADMIN => 'admin.requisitions.index',
            self::ROLE_FINANCE_OFFICER => 'lso-execution.index',
            default => 'rm.dashboard',
        };
    }

    public function homeLabel(): string
    {
        return match ($this->role) {
            self::ROLE_ADMIN, self::ROLE_SUPERVISOR, self::ROLE_EXECUTION_MANAGER, self::ROLE_HEAD_OF_OPERATIONS, self::ROLE_EXECUTION_ADMIN => 'Admin',
            self::ROLE_HEAD_OF_SALES => 'Sales',
            self::ROLE_SALES_ADMIN => 'Approvals',
            self::ROLE_OFFICE_ADMIN => 'Requisitions',
            self::ROLE_FINANCE_OFFICER => 'Execution Dashboard',
            default => 'My Dashboard',
        };
    }

    /**
     * The top nav's account-specific links (2026-09-28, per the boss - a
     * logged-in account should see links to what it can actually reach,
     * not the public dashboard's nav). Deliberately doesn't repeat
     * whatever homeRouteName()/homeLabel() already puts in the header's
     * primary button - these are the next things down. Each entry's
     * 'pattern' drives the active-link highlight via request()->routeIs().
     *
     * @return array<int, array{label: string, route: string, pattern: string}>
     */
    /**
     * Chairman's comments on RM accounts are written by an admin or the Head of Execution (2026-12-03, the boss), and the
     * Head of Sales (2026-12-07).
     */
    public function canWriteChairmanComments(): bool
    {
        return $this->isAdmin() || $this->isHeadOfOperations() || $this->isHeadOfSales();
    }

    public function navLinks(): array
    {
        return match (true) {
            $this->isRm() => [
                ['label' => 'My Day', 'route' => 'pipeline.my-day', 'pattern' => 'pipeline.my-day'],
                ['label' => 'Pipeline', 'route' => 'pipeline.index', 'pattern' => 'pipeline.index'],
                ['label' => 'Job Orders', 'route' => 'job-orders.index', 'pattern' => 'job-orders.*'],
                ['label' => 'Approvals', 'route' => 'approvals.index', 'pattern' => 'approvals.*'],
                ['label' => 'My Clients', 'route' => 'rm.clients.index', 'pattern' => 'rm.clients.*'],
                ['label' => 'My Requisitions', 'route' => 'requisitions.mine', 'pattern' => 'requisitions.mine'],
            ],
            // Supervisors only (not operations) get "My Clients" - a
            // supervisor can now have a client assigned directly to them
            // (2026-10-26), same as an RM, so they need the same
            // self-service entry point to log a report against it.
            $this->isSupervisor() => [
                ['label' => 'Pipeline', 'route' => 'pipeline.index', 'pattern' => 'pipeline.index'],
                ['label' => 'Review', 'route' => 'pipeline.review', 'pattern' => 'pipeline.review'],
                ['label' => 'Job Orders', 'route' => 'job-orders.index', 'pattern' => 'job-orders.*'],
                ['label' => 'Approvals', 'route' => 'approvals.index', 'pattern' => 'approvals.*'],
                ['label' => 'Sales Dashboard', 'route' => 'sales.dashboard', 'pattern' => 'sales.dashboard'],
                ['label' => 'My Clients', 'route' => 'supervisor.clients.index', 'pattern' => 'supervisor.clients.*'],
                ['label' => 'Team Accounts', 'route' => 'admin.users', 'pattern' => 'admin.users*'],
                ['label' => 'Assign RMs', 'route' => 'admin.assign-rms', 'pattern' => 'admin.assign-rms*'],
                ['label' => 'RM Performance', 'route' => 'admin.rm-performance', 'pattern' => 'admin.rm-performance'],
                ['label' => 'Orders', 'route' => 'orders.index', 'pattern' => 'orders.*'],
                ['label' => 'LSOs', 'route' => 'admin.lsos.index', 'pattern' => 'admin.lsos.*'],
                ['label' => 'Lot 2 Revenue', 'route' => 'admin.lso-lots.index', 'pattern' => 'admin.lso-lots.*'],
                ['label' => 'RM Targets', 'route' => 'admin.rm-targets.index', 'pattern' => 'admin.rm-targets.*'],
                ['label' => 'Audit Log', 'route' => 'admin.audit-log', 'pattern' => 'admin.audit-log'],
                ['label' => 'My Requisitions', 'route' => 'requisitions.mine', 'pattern' => 'requisitions.mine'],
            ],
            $this->isSalesAdmin() => [
                ['label' => 'Job Orders', 'route' => 'job-orders.index', 'pattern' => 'job-orders.*'],
                ['label' => 'Pipeline', 'route' => 'pipeline.index', 'pattern' => 'pipeline.index'],
                ['label' => 'Sales Dashboard', 'route' => 'sales.dashboard', 'pattern' => 'sales.dashboard'],
                ['label' => 'My Requisitions', 'route' => 'requisitions.mine', 'pattern' => 'requisitions.mine'],
            ],
            $this->isFinanceOfficer() => [
                ['label' => 'Execution', 'route' => 'execution.index', 'pattern' => 'execution.*'],
                ['label' => 'Sales Dashboard', 'route' => 'sales.dashboard', 'pattern' => 'sales.dashboard'],
                ['label' => 'Pipeline', 'route' => 'pipeline.index', 'pattern' => 'pipeline.index'],
                ['label' => 'Job Orders', 'route' => 'job-orders.index', 'pattern' => 'job-orders.*'],
                ['label' => 'Approvals', 'route' => 'approvals.index', 'pattern' => 'approvals.*'],
                ['label' => 'Reports', 'route' => 'reports.index', 'pattern' => 'reports.*'],
            ],
            $this->isHeadOfSales() => [
                ['label' => 'Pipeline', 'route' => 'pipeline.index', 'pattern' => 'pipeline.index'],
                ['label' => 'Review', 'route' => 'pipeline.review', 'pattern' => 'pipeline.review'],
                ['label' => 'Job Orders', 'route' => 'job-orders.index', 'pattern' => 'job-orders.*'],
                ['label' => 'Approvals', 'route' => 'approvals.index', 'pattern' => 'approvals.*'],
                ['label' => 'Reports', 'route' => 'reports.index', 'pattern' => 'reports.*'],
                ['label' => "Chairman's Comments", 'route' => 'admin.chairman-comments.index', 'pattern' => 'admin.chairman-comments.*'],
                // Acting supervisor for every RM: a supervisor's pages too
                ...($this->isActingSupervisor() ? [
                    ['label' => 'Requisitions', 'route' => 'admin.requisitions.index', 'pattern' => 'admin.requisitions.*'],
                    ['label' => 'LSOs', 'route' => 'admin.lsos.index', 'pattern' => 'admin.lsos.*'],
                    ['label' => 'Lot 2 Revenue', 'route' => 'admin.lso-lots.index', 'pattern' => 'admin.lso-lots.*'],
                    ['label' => 'Team Accounts', 'route' => 'admin.users', 'pattern' => 'admin.users*'],
                    ['label' => 'Assign RMs', 'route' => 'admin.assign-rms', 'pattern' => 'admin.assign-rms*'],
                    ['label' => 'RM Performance', 'route' => 'admin.rm-performance', 'pattern' => 'admin.rm-performance'],
                    ['label' => 'RM Targets', 'route' => 'admin.rm-targets.index', 'pattern' => 'admin.rm-targets.*'],
                    ['label' => 'Audit Log', 'route' => 'admin.audit-log', 'pattern' => 'admin.audit-log'],
                ] : []),
                ['label' => 'My Requisitions', 'route' => 'requisitions.mine', 'pattern' => 'requisitions.mine'],
            ],
            $this->isManagementStaff() => [
                ['label' => 'Execution', 'route' => 'execution.index', 'pattern' => 'execution.*'],
                ['label' => 'Execution Dashboard', 'route' => 'lso-execution.index', 'pattern' => 'lso-execution.index'],
                ...($this->isHeadOfOperations() ? [['label' => "Chairman's Comments", 'route' => 'admin.chairman-comments.index', 'pattern' => 'admin.chairman-comments.*']] : []),
                ['label' => 'Team Accounts', 'route' => 'admin.users', 'pattern' => 'admin.users*'],
                ['label' => 'Assign RMs', 'route' => 'admin.assign-rms', 'pattern' => 'admin.assign-rms*'],
                ['label' => 'RM Performance', 'route' => 'admin.rm-performance', 'pattern' => 'admin.rm-performance'],
                ['label' => 'Orders', 'route' => 'orders.index', 'pattern' => 'orders.*'],
                ['label' => 'LSOs', 'route' => 'admin.lsos.index', 'pattern' => 'admin.lsos.*'],
                ['label' => 'Lot 2 Revenue', 'route' => 'admin.lso-lots.index', 'pattern' => 'admin.lso-lots.*'],
                ['label' => 'RM Targets', 'route' => 'admin.rm-targets.index', 'pattern' => 'admin.rm-targets.*'],
                ['label' => 'Audit Log', 'route' => 'admin.audit-log', 'pattern' => 'admin.audit-log'],
                ['label' => 'My Requisitions', 'route' => 'requisitions.mine', 'pattern' => 'requisitions.mine'],
            ],
            $this->isOfficeAdmin() || $this->isAdmin() => [
                ['label' => 'Pipeline', 'route' => 'pipeline.index', 'pattern' => 'pipeline.index'],
                ['label' => 'Job Orders', 'route' => 'job-orders.index', 'pattern' => 'job-orders.*'],
                ['label' => 'Approvals', 'route' => 'approvals.index', 'pattern' => 'approvals.*'],
                ['label' => 'Execution', 'route' => 'execution.index', 'pattern' => 'execution.*'],
                ['label' => 'Sales Dashboard', 'route' => 'sales.dashboard', 'pattern' => 'sales.dashboard'],
                ['label' => 'Requisitions', 'route' => 'admin.requisitions.index', 'pattern' => 'admin.requisitions.*'],
                ['label' => 'Orders', 'route' => 'orders.index', 'pattern' => 'orders.*'],
                ['label' => 'LSOs', 'route' => 'admin.lsos.index', 'pattern' => 'admin.lsos.*'],
                ['label' => 'Lot 2 Revenue', 'route' => 'admin.lso-lots.index', 'pattern' => 'admin.lso-lots.*'],
                ['label' => 'RM Targets', 'route' => 'admin.rm-targets.index', 'pattern' => 'admin.rm-targets.*'],
                ['label' => 'Nawiri Treasury', 'route' => 'admin.nawiri-treasury.edit', 'pattern' => 'admin.nawiri-treasury.*'],
                ['label' => 'Assign RMs', 'route' => 'admin.assign-rms', 'pattern' => 'admin.assign-rms*'],
                ['label' => 'Team Accounts', 'route' => 'admin.users', 'pattern' => 'admin.users*'],
                ...($this->isAdmin() ? [['label' => "Chairman's Comments", 'route' => 'admin.chairman-comments.index', 'pattern' => 'admin.chairman-comments.*']] : []),
                ['label' => 'Audit Log', 'route' => 'admin.audit-log', 'pattern' => 'admin.audit-log'],
                // The approval-page link above isn't their own submission
                // form - both roles can submit their own request too (see
                // the requisitions.mine route group), so without this
                // there was no way to reach it at all (2026-09-28 fix,
                // found via Joan's account - report a bug if this was
                // hiding behind something more obvious).
                ['label' => 'My Requisitions', 'route' => 'requisitions.mine', 'pattern' => 'requisitions.mine'],
            ],
            default => [],
        };
    }

    /**
     * Active, real (non-demo) RM accounts - the pool used everywhere an
     * RM can be assigned a ministry or client (Assign RMs, RM Performance,
     * client reports, the distribute commands).
     */
    public function scopeAssignableRms($query)
    {
        return $query->where('role', self::ROLE_RM)
            ->where('is_active', true)
            ->where('email', 'not like', '%'.self::DEMO_EMAIL_DOMAIN);
    }

    /**
     * Assignable RMs a given viewer is allowed to see/assign - an admin
     * sees every RM (unchanged); a supervisor sees only their own team, per
     * the boss's "they can only see the ones that are theirs" (2026-09-06).
     * The RM dropdown on Assign RMs, RM Performance, client reports, and
     * the Team Accounts list all filter through this one place.
     */
    public function scopeVisibleRmsFor($query, self $viewer)
    {
        $query->assignableRms();

        if ($viewer->isSupervisor()) {
            $query->where('supervisor_id', $viewer->id);
        }

        return $query;
    }
}
