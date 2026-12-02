<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note the team leaves on a conversation. Only staff see it; it is never texted or sent to the CRM.
 */
class ConversationNote extends Model
{
    use AnnouncesInboxChanges, HasFactory;

    protected $fillable = ['organization_id', 'conversation_id', 'user_id', 'body'];

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
