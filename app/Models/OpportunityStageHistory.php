<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of an opportunity's stage, status or outcome: who, when, why and from where (an RM, an approval, an
 * admin override, the system or the migration). Written only by Opportunity::moveTo(); never edited.
 */
class OpportunityStageHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['opportunity_id', 'from_stage', 'to_stage', 'from_status', 'to_status', 'outcome', 'user_id', 'source', 'note', 'created_at'];

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
