<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One move of a job order through execution, with the note and any stage document. Never edited.
 */
class JobOrderStageHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['job_order_id', 'from_stage', 'to_stage', 'from_status', 'to_status', 'user_id', 'note', 'document_path', 'document_original_filename', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
