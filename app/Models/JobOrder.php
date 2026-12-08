<?php

namespace App\Models;

use App\Support\ExecutionPipeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * A job order (2026-11-30): what an approved Job Order Form hands from Sales to Execution. Execution Managers move it
 * through its lot's stages (ExecutionPipeline), record its collections and register its LSO or service order; at the
 * end it is handed to Finance. A Lot 1 job order starts at value 0: the auction sets the value.
 */
class JobOrder extends Model
{
    protected $fillable = [
        'number', 'parent_id', 'run', 'sales_request_id', 'opportunity_id', 'state_corporation_id', 'government_entity_id', 'lot', 'rm_id',
        'execution_manager_id', 'stage', 'status', 'items', 'hazardous', 'quantity', 'unit', 'frequency', 'location',
        'site_contact', 'value_minor', 'pricing_basis', 'payment_terms', 'reference', 'reference_date', 'start_date',
        'special_requirements', 'planned_collections', 'lso_id', 'service_order_id', 'status_reason', 'legacy',
        'assigned_at', 'accepted_at', 'accepted_by', 'execution_approved_at', 'execution_approved_by', 'stage_changed_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'lot' => 'integer', 'run' => 'integer', 'items' => 'array', 'hazardous' => 'boolean', 'quantity' => 'decimal:2', 'value_minor' => 'integer',
            'reference_date' => 'date', 'start_date' => 'date', 'planned_collections' => 'integer', 'legacy' => 'boolean',
            'assigned_at' => 'datetime', 'accepted_at' => 'datetime', 'execution_approved_at' => 'datetime', 'stage_changed_at' => 'datetime', 'completed_at' => 'datetime',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('run');
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function salesRequest(): BelongsTo
    {
        return $this->belongsTo(SalesRequest::class);
    }

    public function stateCorporation(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class)->withTrashed();
    }

    public function governmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class)->withTrashed();
    }

    public function rm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rm_id');
    }

    public function executionManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'execution_manager_id');
    }

    /**
     * The Head of Execution who approved it for execution (2026-12-07).
     */
    public function executionApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'execution_approved_by');
    }

    public function isExecutionApproved(): bool
    {
        return $this->execution_approved_at !== null;
    }

    public function lso(): BelongsTo
    {
        return $this->belongsTo(Lso::class);
    }

    public function serviceOrder(): BelongsTo
    {
        return $this->belongsTo(ServiceOrder::class);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(Collection::class);
    }

    public function executionPlan(): HasOne
    {
        return $this->hasOne(ExecutionPlan::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(JobOrderStageHistory::class)->orderBy('created_at')->orderBy('id');
    }

    public function client(): StateCorporation|GovernmentEntity|null
    {
        return $this->stateCorporation ?? $this->governmentEntity;
    }

    public function stageLabel(): string
    {
        return ExecutionPipeline::label($this->lot, $this->stage);
    }

    public function statusLabel(): string
    {
        return ExecutionPipeline::STATUSES[$this->status] ?? $this->status;
    }

    /**
     * Stages done out of the lot's stages: the operational progress, not money.
     *
     * @return array{done: int, total: int, pct: int}
     */
    public function progress(): array
    {
        $total = count(ExecutionPipeline::STAGES[$this->lot] ?? []);
        $done = $this->status === 'completed' ? $total : ExecutionPipeline::number($this->lot, $this->stage) - 1;

        return ['done' => $done, 'total' => $total, 'pct' => $total > 0 ? (int) round($done / $total * 100) : 0];
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    /**
     * Who has the job order now, for lists and headers: its Execution Manager only once the Execution Admin has
     * assigned it, so the proposed one is never shown as holding it while it waits for approval (2026-12-08).
     */
    public function holderLabel(): string
    {
        return match (true) {
            $this->isAccepted() => $this->executionManager?->name ?? 'Unassigned',
            $this->isExecutionApproved() => 'With the Execution Admin to assign',
            default => 'With the Head of Execution to approve',
        };
    }

    /**
     * The active Execution Manager with the fewest open job orders: who an approved job order is proposed to.
     */
    public static function proposeManager(): ?User
    {
        return User::where('role', User::ROLE_EXECUTION_MANAGER)->where('is_active', true)
            ->withCount(['executionJobOrders as open_count' => fn ($q) => $q->whereIn('status', ['in_progress', 'on_hold'])])
            ->orderBy('open_count')->orderBy('id')->first();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['in_progress', 'on_hold'], true);
    }

    /**
     * In progress with no stage movement for STALE_DAYS: stalled operationally, whatever has been paid.
     */
    public function isStalled(): bool
    {
        return $this->status === 'in_progress' && ($this->stage_changed_at ?? $this->created_at)->lt(now()->subDays(ExecutionPipeline::STALE_DAYS));
    }

    /**
     * The SLA (2026-12-03, the boss): the execution plan's start and end dates when there is a plan, otherwise the
     * job order form's required start date (no end).
     *
     * @return array{start: ?Carbon, end: ?Carbon}
     */
    public function slaDates(): array
    {
        $plan = $this->executionPlan;

        return $plan ? ['start' => $plan->start_date, 'end' => $plan->end_date] : ['start' => $this->start_date, 'end' => null];
    }

    /**
     * Open and past its SLA: stalled, still at "Job order received" after the start date, or not finished by the end
     * date.
     */
    public function slaBreached(): bool
    {
        if (! $this->isOpen()) {
            return false;
        }
        ['start' => $start, 'end' => $end] = $this->slaDates();

        return $this->isStalled()
            || ($start?->lt(today()) && $this->stage === ExecutionPipeline::RECEIVED)
            || (bool) $end?->lt(today());
    }

    public function daysInStage(): int
    {
        return (int) ($this->stage_changed_at ?? $this->created_at)->copy()->startOfDay()->diffInDays(today());
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', ['in_progress', 'on_hold']);
    }

    /**
     * Approved by the Head of Sales, waiting for the Head of Execution to approve or reject.
     */
    public function scopeAwaitingApproval(Builder $query): Builder
    {
        return $query->open()->whereNull('accepted_at')->whereNull('execution_approved_at');
    }

    /**
     * Approved by the Head of Execution, waiting for the Execution Admin to assign the Execution Manager (2026-12-07).
     */
    public function scopeAwaitingAssignment(Builder $query): Builder
    {
        return $query->open()->whereNull('accepted_at')->whereNotNull('execution_approved_at');
    }

    /**
     * Rejected by the Head of Execution and back with the Head of Sales (never accepted into execution).
     */
    public function scopeRejectedByOperations(Builder $query): Builder
    {
        return $query->where('status', 'returned_to_sales')->whereNull('accepted_at');
    }

    /**
     * The next job order number for this year: JO-2026-00001, JO-2026-00002, ... (5 digits since 2026-12-07, per the
     * boss). Repeat runs (JO-2026-00001-R2) are skipped so they never set the sequence.
     */
    public static function nextNumber(): string
    {
        $year = now()->year;
        $sequence = static::query()->where('number', 'like', "JO-{$year}-%")->pluck('number')
            ->map(fn (string $number) => preg_match('/^JO-\d{4}-(\d+)$/', $number, $m) ? (int) $m[1] : 0)
            ->max() ?? 0;

        return sprintf('JO-%d-%05d', $year, $sequence + 1);
    }
}
