<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A chairman's comment on an RM's account (2026-12-03, the boss): written by an admin or the Head of Operations,
 * shown on the RM's dashboard, and marked read when the RM first sees it.
 */
class ChairmanComment extends Model
{
    protected $fillable = ['rm_id', 'author_id', 'body', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function rm(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rm_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
