<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A request an RM sends up the approval chain (2026-11-30, Prompt v2 section 7): a job order, an account closing or
 * deleting an account. RM, then the RM's supervisor, then the Head of Sales. The form's fields are kept in data.
 */
class SalesRequest extends Model
{
    public const TYPES = ['job_order' => 'Job order', 'job_order_cancel' => 'Cancel a job order', 'closing' => 'Account closing', 'delete' => 'Delete account'];

    public const STATUSES = [
        'draft' => 'Draft', 'submitted' => 'With the supervisor', 'with_sales_admin' => 'With the Sales Admin', 'supervisor_approved' => 'With the Head of Sales',
        'returned' => 'Returned to the RM', 'rejected' => 'Rejected', 'approved' => 'Approved', 'withdrawn' => 'Withdrawn',
    ];

    /**
     * Days a level has to decide before the request is overdue (Prompt v2: two working days).
     */
    public const SLA_WORKING_DAYS = 2;

    /** Waiting for a decision: with the supervisor, the Sales Admin (job orders) or the Head of Sales. */
    public const PENDING = ['submitted', 'with_sales_admin', 'supervisor_approved'];

    protected $fillable = ['type', 'opportunity_id', 'state_corporation_id', 'government_entity_id', 'status', 'version', 'data', 'submitted_by', 'rm_id', 'submitted_at', 'decided_at'];

    protected function casts(): array
    {
        return ['data' => 'array', 'submitted_at' => 'datetime', 'decided_at' => 'datetime', 'version' => 'integer'];
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function stateCorporation(): BelongsTo
    {
        return $this->belongsTo(StateCorporation::class)->withTrashed();
    }

    public function governmentEntity(): BelongsTo
    {
        return $this->belongsTo(GovernmentEntity::class)->withTrashed();
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * The client's RM the request counts for: its figures and commission (2026-12-07). The submitter fills it in: the
     * RM themselves, or the Sales Admin for a job order.
     */
    public function rm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rm_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(ApprovalStep::class)->orderBy('created_at')->orderBy('id');
    }

    public function jobOrder(): HasOne
    {
        return $this->hasOne(JobOrder::class);
    }

    public function client(): StateCorporation|GovernmentEntity|null
    {
        return $this->stateCorporation ?? $this->governmentEntity;
    }

    public function isPending(): bool
    {
        return in_array($this->status, self::PENDING, true);
    }

    /**
     * Waiting longer than the SLA at its current level.
     */
    public function isOverdue(): bool
    {
        $since = $this->steps->last()?->created_at ?? $this->submitted_at;

        return $this->isPending() && $since !== null && $since->copy()->addWeekdays(self::SLA_WORKING_DAYS)->isPast();
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereIn('status', self::PENDING);
    }
}
