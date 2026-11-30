<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A dated, owned next step on an opportunity (2026-11-30), created by a report: replaces the free-text next action
 * and the loose follow-up date.
 */
class NextAction extends Model
{
    protected $fillable = ['opportunity_id', 'client_report_id', 'type', 'due_date', 'owner_id', 'status', 'note', 'done_at'];

    protected function casts(): array
    {
        return ['due_date' => 'date', 'done_at' => 'datetime'];
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function isOverdue(): bool
    {
        return $this->status === 'open' && $this->due_date->lt(today());
    }
}
