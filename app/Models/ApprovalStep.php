<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step on a request's approval chain: who submitted, approved, returned, rejected or withdrew it, at which
 * level and version, with their comment. Written only by ApprovalService.
 */
class ApprovalStep extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['sales_request_id', 'level', 'action', 'user_id', 'comment', 'version', 'created_at'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
