<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Call extends Model
{
    use AnnouncesInboxChanges;

    /**
     * Outbound call outcomes. "Connected", "no-answer", "busy", "failed" and "canceled" describe the person called;
     * the others mean the call never got past the staff member's own phone.
     */
    public const OUTBOUND_REACHED = ['connected', 'no-answer', 'busy', 'failed', 'canceled'];

    protected $fillable = ['organization_id', 'conversation_id', 'call_sid', 'direction', 'from', 'to', 'extension_id', 'user_id', 'status', 'outcome', 'texted_back_at', 'accepted', 'duration', 'crm_activity_id'];

    protected $attributes = [
        'direction' => 'inbound',
    ];

    protected function casts(): array
    {
        return ['accepted' => 'boolean', 'texted_back_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOutbound(): bool
    {
        return $this->direction === 'outbound';
    }

    /**
     * Whether the person being called was actually dialed, so the attempt belongs in the CRM.
     */
    public function reachedTheOtherPerson(): bool
    {
        return $this->isOutbound() && in_array($this->outcome, self::OUTBOUND_REACHED, true);
    }

    public function voicemail(): HasOne
    {
        return $this->hasOne(Voicemail::class);
    }
}
