<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reviewer's comment on a report (2026-11-30; the Head of Sales since 2026-12-14), visible to the RM, who
 * acknowledges it.
 */
class ReportComment extends Model
{
    protected $fillable = ['client_report_id', 'user_id', 'body', 'acknowledged_at'];

    protected function casts(): array
    {
        return ['acknowledged_at' => 'datetime'];
    }

    public function report(): BelongsTo
    {
        return $this->belongsTo(ClientReport::class, 'client_report_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
