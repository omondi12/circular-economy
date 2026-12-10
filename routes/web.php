<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChairmanCommentController;
use App\Http\Controllers\ClientReportController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExecutionController;
use App\Http\Controllers\JobOrderRequestController;
use App\Http\Controllers\LsoController;
use App\Http\Controllers\LsoExecutionController;
use App\Http\Controllers\NawiriTreasuryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PipelineController;
use App\Http\Controllers\RequisitionController;
use App\Http\Controllers\RmAllocationController;
use App\Http\Controllers\RmDashboardController;
use App\Http\Controllers\RmTargetController;
use App\Http\Controllers\SalesDashboardController;
use App\Http\Controllers\ServiceOrderController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

// Sensitive operational detail (client/ministry/materials data) - not
// truly public anymore (2026-09-30, per the boss). An anonymous visitor
// is sent to /login unless the request carries the shared secret link
// (?key=...) or already unlocked it earlier this session; a logged-in
// user of any role always sees it. See EnsurePublicDashboardKey. Data
// entry still requires a real RM login regardless.
Route::middleware('dashboard.key')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/entities', [DashboardController::class, 'entitiesIndex'])->name('entities.index');
    Route::get('/materials', [DashboardController::class, 'materialsIndex'])->name('materials.index');
    Route::get('/ministries', [DashboardController::class, 'ministriesIndex'])->name('ministries.index');
    Route::get('/ministries/{ministry}', [DashboardController::class, 'ministryShow'])->name('ministries.show');
    Route::get('/ministries/{ministry}/departments/{department}', [DashboardController::class, 'departmentShow'])->name('ministries.departments.show');
    Route::get('/state-departments', [DashboardController::class, 'stateDepartmentsIndex'])->name('state-departments.index');
    Route::get('/state-departments/{department}', [DashboardController::class, 'stateDepartmentShow'])->name('state-departments.show');
    Route::get('/state-corporations', [DashboardController::class, 'stateCorporationsIndex'])->name('state-corporations.index');
    Route::get('/state-corporations/export', [DashboardController::class, 'stateCorporationsExport'])->name('state-corporations.export');
    Route::get('/state-corporations/{stateCorporation}', [DashboardController::class, 'stateCorporationShow'])->name('state-corporations.show');
    Route::get('/relationship-managers', [DashboardController::class, 'relationshipManagersIndex'])->name('relationship-managers.index');
    Route::get('/relationship-managers/{rm}', [DashboardController::class, 'relationshipManagerShow'])->name('relationship-managers.show');
    Route::get('/supervisors', [DashboardController::class, 'supervisorsIndex'])->name('supervisors.index');
    Route::get('/material-items', [DashboardController::class, 'materialItemsIndex'])->name('material-items.index');
    Route::get('/feasibility-study', [DashboardController::class, 'feasibilityStudyIndex'])->name('feasibility-study.index');
    Route::get('/reports', [ClientReportController::class, 'all'])->name('reports.index');
    Route::get('/reports/analysis', [ClientReportController::class, 'analysis'])->name('reports.analysis');
    Route::get('/reports/{report}/document', [ClientReportController::class, 'document'])->name('reports.document');
    Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/orders/export', [OrderController::class, 'export'])->name('orders.export');
    Route::get('/lso-execution', [LsoExecutionController::class, 'index'])->name('lso-execution.index');
    Route::get('/sales-dashboard', [SalesDashboardController::class, 'index'])->name('sales.dashboard');

    Route::prefix('collections')->name('collections.')->group(function () {
        Route::get('/', [CollectionController::class, 'index'])->name('index');
        Route::get('/{collection}', [CollectionController::class, 'show'])->name('show');
    });
});

// Streams a file from the public disk through PHP instead of relying on
// the public/storage symlink - the production webserver doesn't follow
// it for static files (see User::profilePhotoUrl()).
Route::get('/photos/{path}', function (string $path) {
    abort_unless(Storage::disk('public')->exists($path), 404);

    return Storage::disk('public')->response($path);
})->where('path', '.*')->name('photos.show');

// Public, PIN-gated (not a login - a system-generated PIN handed to the
// boss, per his brief, since admin accounts are shared among several
// people). See RequisitionController's class docblock.
Route::get('/facilitation', [RequisitionController::class, 'publicIndex'])->name('requisitions.public');
Route::post('/facilitation/unlock', [RequisitionController::class, 'unlockPublic'])->name('requisitions.public.unlock');

Route::get('/login', [AuthController::class, 'showLogin'])->name('login')->middleware('guest');
Route::post('/login', [AuthController::class, 'login'])->middleware('guest');
// RMs arriving from Agent 360 with a signed one-time pass (no CSRF: the signature is the check)
Route::post('/sso/agent360', [AuthController::class, 'agent360'])->middleware('throttle:30,1')->name('sso.agent360');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout')->middleware('auth');

// Streams a private LSO document (financial evidence) through PHP from
// the `local` disk - deliberately not the public /photos/{path} pattern
// above. Any authenticated user can hit this URL; LsoController::document()
// does the real authorization via Lso::scopeVisibleTo().
Route::get('/lso/{lso}/document', [LsoController::class, 'document'])->middleware('auth')->name('lso.document.show');
Route::get('/service-orders/{serviceOrder}/document', [ServiceOrderController::class, 'document'])->middleware('auth')->name('service-orders.document');

// Every logged-in account's own small profile page (photo upload, own
// Nawiri phone number) - available to any role, not just RMs.
Route::prefix('account')->name('account.')->middleware('auth')->group(function () {
    Route::get('/profile', [AccountController::class, 'edit'])->name('profile.edit');
    Route::post('/profile', [AccountController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [AccountController::class, 'destroy'])->name('profile.destroy');
    Route::post('/phone', [AccountController::class, 'updatePhone'])->name('phone.update');
    Route::post('/password', [AccountController::class, 'updatePassword'])->name('password.update');
});

// RM area - each RM sees only their own submissions and can record new
// collections. Admins can reach the same area too (useful for testing/
// helping an RM), gated by role:rm,admin.
Route::prefix('rm')->name('rm.')->middleware(['auth', 'role:rm,admin'])->group(function () {
    Route::get('/', [RmDashboardController::class, 'index'])->name('dashboard');
    Route::get('/collections/create', [RmDashboardController::class, 'create'])->name('collections.create');
    Route::post('/collections', [RmDashboardController::class, 'store'])->name('collections.store');

    Route::get('/clients', [ClientReportController::class, 'rmClients'])->name('clients.index');
    Route::get('/clients/{client}/reports', [ClientReportController::class, 'rmShow'])->name('clients.reports.index');
    Route::post('/clients/{client}/reports', [ClientReportController::class, 'rmStore'])->name('clients.reports.store');
    Route::get('/entities/{entity}/reports', [ClientReportController::class, 'rmEntityShow'])->name('entities.reports.index');
    Route::post('/entities/{entity}/reports', [ClientReportController::class, 'rmEntityStore'])->name('entities.reports.store');

    Route::get('/reports/{report}/edit', [ClientReportController::class, 'rmEditReport'])->name('reports.edit');
    Route::put('/reports/{report}', [ClientReportController::class, 'rmUpdateReport'])->name('reports.update');

    // No index/create here - an LSO is now recorded as part of "Record a
    // Collection" (Lot 1 only). This stays so an RM can reopen their LSO
    // (linked from a collection in "My Submissions") to record a payment
    // against it for Finance/Admin to confirm.
    Route::get('/lsos/{lso}', [LsoController::class, 'show'])->name('lsos.show');
    Route::post('/lsos/{lso}/payments', [LsoController::class, 'storePayment'])->name('lsos.payments.store');
});

// A supervisor's own version of the RM client/report routes above, for a
// client assigned directly to them rather than delegated to their RM
// team (2026-10-26, per the boss - "we had put supervisor to have
// clients, we need to enable them to log a report"). Same controller
// actions as the rm.* routes - every query inside them already matched
// by user id, not role - just reachable at a path a supervisor's role
// is actually allowed into. No collections/LSO routes here: this is
// specifically about a supervisor logging a report, not taking on an
// RM's full data-entry workflow.
Route::prefix('supervisor')->name('supervisor.')->middleware(['auth', 'role:supervisor,admin'])->group(function () {
    Route::get('/clients', [ClientReportController::class, 'rmClients'])->name('clients.index');
    Route::get('/clients/{client}/reports', [ClientReportController::class, 'rmShow'])->name('clients.reports.index');
    Route::post('/clients/{client}/reports', [ClientReportController::class, 'rmStore'])->name('clients.reports.store');
    Route::get('/entities/{entity}/reports', [ClientReportController::class, 'rmEntityShow'])->name('entities.reports.index');
    Route::post('/entities/{entity}/reports', [ClientReportController::class, 'rmEntityStore'])->name('entities.reports.store');

    Route::get('/reports/{report}/edit', [ClientReportController::class, 'rmEditReport'])->name('reports.edit');
    Route::put('/reports/{report}', [ClientReportController::class, 'rmUpdateReport'])->name('reports.update');
});

// Sales pipeline, approvals and execution (2026-11-30, Prompt v2 phases C to E). Who may do what on each record is
// checked in OpportunityService, ApprovalService and ExecutionService; these groups only keep out roles with no part.
Route::middleware(['auth', 'role:rm,supervisor,head_of_sales,sales_admin,admin,office_admin,execution_manager,head_of_operations,execution_admin,finance_officer'])->group(function () {
    Route::get('/pipeline', [PipelineController::class, 'index'])->name('pipeline.index');
    Route::get('/pipeline/review', [PipelineController::class, 'review'])->name('pipeline.review');
    Route::get('/my-day', [PipelineController::class, 'myDay'])->name('pipeline.my-day');
    Route::get('/pipeline/{opportunity}', [PipelineController::class, 'show'])->name('pipeline.show');
    Route::post('/pipeline/{opportunity}/stage', [PipelineController::class, 'move'])->name('pipeline.move');
    Route::post('/pipeline/{opportunity}/next-actions', [PipelineController::class, 'storeNextAction'])->name('pipeline.next-actions.store');
    Route::post('/next-actions/{nextAction}/done', [PipelineController::class, 'completeNextAction'])->name('next-actions.done');
    Route::post('/reports/{report}/review', [PipelineController::class, 'reviewReport'])->name('reports.review');
    Route::post('/report-comments/{comment}/acknowledge', [PipelineController::class, 'acknowledge'])->name('report-comments.acknowledge');

    Route::get('/job-orders', [JobOrderRequestController::class, 'index'])->name('job-orders.index');
    Route::post('/job-orders', [JobOrderRequestController::class, 'start'])->name('job-orders.start');
    Route::post('/job-orders/asks', [JobOrderRequestController::class, 'ask'])->name('job-orders.ask');
    Route::post('/job-orders/asks/{ask}/decline', [JobOrderRequestController::class, 'decline'])->name('job-orders.asks.decline');
    Route::get('/job-orders/asks/{ask}/attachments/{index}', [JobOrderRequestController::class, 'attachment'])->whereNumber('index')->name('job-orders.asks.attachment');
    Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::get('/approvals/create', [ApprovalController::class, 'create'])->name('approvals.create');
    Route::post('/approvals/delegates', [ApprovalController::class, 'storeDelegate'])->name('approvals.delegates.store');
    Route::delete('/approvals/delegates/{delegate}', [ApprovalController::class, 'destroyDelegate'])->name('approvals.delegates.destroy');
    Route::post('/approvals', [ApprovalController::class, 'store'])->name('approvals.store');
    Route::get('/approvals/{salesRequest}', [ApprovalController::class, 'show'])->name('approvals.show');
    Route::post('/approvals/{salesRequest}/act', [ApprovalController::class, 'act'])->name('approvals.act');
    Route::put('/approvals/{salesRequest}', [ApprovalController::class, 'resubmit'])->name('approvals.resubmit');
    Route::post('/approvals/{salesRequest}/withdraw', [ApprovalController::class, 'withdraw'])->name('approvals.withdraw');
    Route::get('/approvals/{salesRequest}/attachment/{index?}', [ApprovalController::class, 'attachment'])->whereNumber('index')->name('approvals.attachment');
    Route::get('/approvals/{salesRequest}/lso-document', [ApprovalController::class, 'lsoDocument'])->name('approvals.lso-document');

    Route::get('/execution', [ExecutionController::class, 'index'])->name('execution.index');
    Route::get('/execution/job-orders/{jobOrder}', [ExecutionController::class, 'show'])->name('execution.show');
    Route::post('/execution/job-orders/{jobOrder}/approve', [ExecutionController::class, 'approve'])->name('execution.approve');
    Route::post('/execution/job-orders/{jobOrder}/accept', [ExecutionController::class, 'accept'])->name('execution.accept');
    Route::post('/execution/job-orders/{jobOrder}/reject', [ExecutionController::class, 'reject'])->name('execution.reject');
    Route::post('/execution/job-orders/{jobOrder}/assign', [ExecutionController::class, 'assign'])->name('execution.assign');
    Route::post('/execution/job-orders/{jobOrder}/advance', [ExecutionController::class, 'advance'])->name('execution.advance');
    Route::post('/execution/job-orders/{jobOrder}/status', [ExecutionController::class, 'status'])->name('execution.status');
    Route::post('/execution/job-orders/{jobOrder}/cancel', [ExecutionController::class, 'requestCancellation'])->name('execution.cancel');
    Route::post('/execution/job-orders/{jobOrder}/next-run', [ExecutionController::class, 'nextRun'])->name('execution.next-run');
    Route::post('/execution/job-orders/{jobOrder}/plan', [ExecutionController::class, 'savePlan'])->name('execution.plan.save');
    Route::post('/execution/plans/{plan}/review', [ExecutionController::class, 'reviewPlan'])->name('execution.plan.review');
    Route::post('/execution/job-orders/{jobOrder}/order', [ExecutionController::class, 'registerOrder'])->name('execution.register-order');
    Route::post('/execution/job-orders/{jobOrder}/auction-value', [ExecutionController::class, 'auctionValue'])->name('execution.auction-value');
    Route::post('/execution/job-orders/{jobOrder}/collections', [ExecutionController::class, 'storeCollection'])->name('execution.collections.store');
    Route::get('/execution/documents/{entry}', [ExecutionController::class, 'document'])->name('execution.document');
});

// A requester's own facilitation (transport/airtime) requests - RMs,
// Supervisors, Office Admins and Operations all request for themselves
// (2026-09-28); admins can reach it too (harmless, they just won't have
// anything to request in practice).
Route::prefix('requisitions')->name('requisitions.')->middleware(['auth', 'role:rm,supervisor,office_admin,admin,execution_manager,head_of_sales,sales_admin,head_of_operations,execution_admin'])->group(function () {
    Route::get('/', [RequisitionController::class, 'mine'])->name('mine');
    Route::post('/', [RequisitionController::class, 'store'])->name('store');
});

// Admin area - manage RM accounts and review the audit log. Supervisors get
// the same access as admins here (2026-09-05 decision), just under their
// own login so their actions are attributed to them, not shared credentials.
// Operations gets the same breadth too (2026-09-28), deliberately excluded
// from Requisitions/Facilitation and Nawiri Treasury - see the
// ROLE_EXECUTION_MANAGER docblock on the User model. Office Admin also gets it
// (2026-09-28) - unlike Operations, on top of their existing Requisitions
// and Nawiri Treasury access, not instead of it.
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin,supervisor,execution_manager,office_admin,head_of_operations,execution_admin'])->group(function () {
    Route::get('/', [AdminController::class, 'dashboard'])->name('dashboard');
    Route::get('/users', [AdminController::class, 'users'])->name('users');
    Route::get('/users/create', [AdminController::class, 'createUser'])->name('users.create');
    Route::post('/users', [AdminController::class, 'storeUser'])->name('users.store');
    Route::get('/users/{user}/edit', [AdminController::class, 'editUser'])->name('users.edit');
    Route::put('/users/{user}', [AdminController::class, 'updateUser'])->name('users.update');
    Route::post('/users/{user}/toggle', [AdminController::class, 'toggleUser'])->name('users.toggle');
    Route::delete('/users/{user}', [AdminController::class, 'destroyUser'])->name('users.destroy');
    Route::get('/audit-log', [AdminController::class, 'auditLog'])->name('audit-log');
    Route::get('/rm-performance', [AdminController::class, 'rmPerformance'])->name('rm-performance');

    Route::get('/assign-rms', [AdminController::class, 'assignRms'])->name('assign-rms');
    Route::post('/assign-rms/ministries/distribute', [AdminController::class, 'distributeMinistries'])->name('assign-rms.ministries.distribute');
    Route::post('/assign-rms/ministries/{ministry}', [AdminController::class, 'assignMinistryRm'])->name('assign-rms.ministries.update');
    Route::post('/assign-rms/state-departments/{stateDepartment}', [AdminController::class, 'assignStateDepartmentRm'])->name('assign-rms.state-departments.update');
    Route::post('/assign-rms/institutions/{institution}', [AdminController::class, 'assignInstitutionRm'])->name('assign-rms.institutions.update');
    Route::post('/assign-rms/state-departments/{stateDepartment}/contact', [AdminController::class, 'updateStateDepartmentContact'])->name('assign-rms.state-departments.contact');
    Route::post('/assign-rms/clients', [AdminController::class, 'storeClient'])->name('assign-rms.clients.store');
    Route::delete('/assign-rms/clients/{stateCorporation}', [AdminController::class, 'destroyClient'])->name('assign-rms.clients.destroy');
    Route::post('/assign-rms/clients/distribute', [AdminController::class, 'distributeClients'])->name('assign-rms.clients.distribute');
    Route::post('/assign-rms/clients/{stateCorporation}', [AdminController::class, 'assignClientRm'])->name('assign-rms.clients.update');
    Route::post('/assign-rms/clients/{stateCorporation}/ceo', [AdminController::class, 'updateClientCeo'])->name('assign-rms.clients.ceo');
    Route::post('/assign-rms/supervisor/{user}', [AdminController::class, 'assignRmSupervisor'])->name('assign-rms.supervisor.update');

    Route::get('/clients/{client}/reports', [ClientReportController::class, 'index'])->name('clients.reports.index');
    Route::post('/clients/{client}/reports', [ClientReportController::class, 'store'])->name('clients.reports.store');

    Route::get('/reports/{report}/edit', [ClientReportController::class, 'editReport'])->name('reports.edit');
    Route::put('/reports/{report}', [ClientReportController::class, 'updateReport'])->name('reports.update');

    Route::get('/lsos', [LsoController::class, 'adminIndex'])->name('lsos.index');
    Route::get('/lsos/{lso}', [LsoController::class, 'show'])->name('lsos.show');

    Route::get('/lso-lots', [LsoController::class, 'lsoLotsIndex'])->name('lso-lots.index');

    Route::get('/allocation', [RmAllocationController::class, 'index'])->name('allocation.index');
    Route::post('/allocation/areas', [RmAllocationController::class, 'saveAreas'])->name('allocation.areas');
    Route::get('/allocation/balance/{supervisor}', [RmAllocationController::class, 'balance'])->name('allocation.balance');
    Route::post('/allocation/balance/{supervisor}', [RmAllocationController::class, 'applyBalance'])->name('allocation.balance.apply');
    Route::get('/allocation/random', [RmAllocationController::class, 'random'])->name('allocation.random');
    Route::post('/allocation/random', [RmAllocationController::class, 'applyRandom'])->name('allocation.random.apply');

    // Lot 2 service orders (the client's order and its scanned document); attaching is checked in the controller
    Route::get('/service-orders/create', [ServiceOrderController::class, 'create'])->name('service-orders.create');
    Route::post('/service-orders', [ServiceOrderController::class, 'store'])->name('service-orders.store');

    Route::get('/rm-targets', [RmTargetController::class, 'index'])->name('rm-targets.index');
    Route::post('/rm-targets', [RmTargetController::class, 'store'])->name('rm-targets.store');
});

// Admins and Office Admins can configure the treasury used for payments.
// Chairman's comments on RM accounts (2026-12-03): admins and the Head of Execution; the Head of Sales too (2026-12-07)
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin,head_of_operations,head_of_sales'])->group(function () {
    Route::get('/chairmans-comments', [ChairmanCommentController::class, 'index'])->name('chairman-comments.index');
    Route::post('/chairmans-comments', [ChairmanCommentController::class, 'store'])->name('chairman-comments.store');
    Route::delete('/chairmans-comments/{comment}', [ChairmanCommentController::class, 'destroy'])->name('chairman-comments.destroy');
});

Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin,office_admin'])->group(function () {
    Route::get('/nawiri-treasury', [NawiriTreasuryController::class, 'edit'])->name('nawiri-treasury.edit');
    Route::put('/nawiri-treasury', [NawiriTreasuryController::class, 'update'])->name('nawiri-treasury.update');
});

// Requisition approvals - admin, supervisor, AND office_admin (2026-09-19)
// can all view, approve, and decline. Only Office Admins can pay. Kept as
// its own group (still under /admin/... URLs for continuity) rather than
// inside the main admin group
// above, since an Office Admin should NOT reach the rest of /admin
// (clients, ministries, team accounts, audit log) - see the
// ROLE_OFFICE_ADMIN docblock on the User model.
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin,supervisor,office_admin'])->group(function () {
    Route::get('/requisitions', [RequisitionController::class, 'adminIndex'])->name('requisitions.index');
    Route::get('/requisitions/export', [RequisitionController::class, 'exportApproved'])->name('requisitions.export');
    Route::get('/requisitions/{requisition}/edit', [RequisitionController::class, 'edit'])->name('requisitions.edit');
    Route::put('/requisitions/{requisition}', [RequisitionController::class, 'update'])->name('requisitions.update');
    Route::post('/requisitions/pin/regenerate', [RequisitionController::class, 'regeneratePin'])->name('requisitions.pin.regenerate');
    Route::post('/requisitions/{requisition}/transport/approve', [RequisitionController::class, 'approveTransport'])->name('requisitions.transport.approve');
    Route::post('/requisitions/{requisition}/transport/decline', [RequisitionController::class, 'declineTransport'])->name('requisitions.transport.decline');
    Route::post('/requisitions/{requisition}/airtime/approve', [RequisitionController::class, 'approveAirtime'])->name('requisitions.airtime.approve');
    Route::post('/requisitions/{requisition}/airtime/decline', [RequisitionController::class, 'declineAirtime'])->name('requisitions.airtime.decline');

    Route::middleware('role:office_admin')->group(function () {
        Route::post('/requisitions/{requisition}/transport/pay', [RequisitionController::class, 'payTransport'])->name('requisitions.transport.pay');
        Route::post('/requisitions/{requisition}/airtime/pay', [RequisitionController::class, 'payAirtime'])->name('requisitions.airtime.pay');
        Route::post('/requisition-payments/{payment}/reconcile', [RequisitionController::class, 'reconcilePayment'])->name('requisition-payments.reconcile');
        Route::post('/requisition-payments/{payment}/authorize', [RequisitionController::class, 'authorizePayment'])->middleware('throttle:10,1')->name('requisition-payments.authorize');
        Route::post('/requisition-payments/{payment}/otp', [RequisitionController::class, 'resendPaymentOtp'])->middleware('throttle:3,1')->name('requisition-payments.otp');
    });

    Route::post('/lso-payments/{payment}/confirm', [LsoController::class, 'confirmPayment'])->name('lso-payments.confirm');
    Route::post('/lso-payments/{payment}/reject', [LsoController::class, 'rejectPayment'])->name('lso-payments.reject');

    Route::post('/lso-lots/{lsoLot}/confirm', [LsoController::class, 'confirmLsoLot'])->name('lso-lots.confirm');
    Route::post('/lso-lots/{lsoLot}/reject', [LsoController::class, 'rejectLsoLot'])->name('lso-lots.reject');
});
