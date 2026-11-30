<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A stand-in approver: delegate decides requests in user's place from starts_on to ends_on (2026-11-30).
 */
class ApprovalDelegate extends Model
{
    protected $fillable = ['user_id', 'delegate_id', 'starts_on', 'ends_on', 'created_by'];

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today());
    }
}
