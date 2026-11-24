<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Voicemail extends Model
{
    protected $fillable = ['organization_id', 'conversation_id', 'call_id', 'extension_id', 'emergency', 'recording_sid', 'recording_url', 'audio_path', 'duration', 'transcript', 'from', 'heard_at', 'crm_activity_id'];

    protected function casts(): array
    {
        return ['heard_at' => 'datetime', 'emergency' => 'boolean'];
    }

    /**
     * Whose mailbox this message is in: a person from the menu, the emergency mailbox, or null for the general one.
     */
    public function mailboxName(): ?string
    {
        return $this->extension?->name ?? ($this->emergency ? 'Emergency' : null);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function call(): BelongsTo
    {
        return $this->belongsTo(Call::class);
    }

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class);
    }
}
