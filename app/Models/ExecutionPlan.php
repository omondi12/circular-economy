<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A job order's execution plan (2026-12-03, the boss): dates, collaborators, notes and up to ten milestones (five until 2026-12-09), made by
 * the Execution Manager and approved or returned by the Head of Execution (ExecutionService). Its dates are the job
 * order's SLA.
 *
 * @property list<array{title: string, due_date: ?string}> $milestones
 */
class ExecutionPlan extends Model
{
    public const MAX_MILESTONES = 10;

    public const STATUSES = ['submitted' => 'Waiting for the Head of Execution', 'approved' => 'Approved', 'returned' => 'Returned for changes'];

    /** @var array<string, mixed> */
    protected $attributes = ['milestones' => '[]', 'status' => 'submitted'];

    protected $fillable = [
        'job_order_id', 'start_date', 'end_date', 'collaborators', 'notes', 'milestones', 'status',
        'submitted_by', 'submitted_at', 'reviewed_by', 'reviewed_at', 'review_comment',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'end_date' => 'date', 'milestones' => 'array',
            'submitted_at' => 'datetime', 'reviewed_at' => 'datetime',
        ];
    }

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isPending(): bool
    {
        return $this->status === 'submitted';
    }
}
