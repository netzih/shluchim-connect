<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A text the team sends often, like service times or directions, ready to drop into a reply.
 */
class SavedReply extends Model
{
    use HasFactory;

    protected $fillable = ['organization_id', 'title', 'body'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
