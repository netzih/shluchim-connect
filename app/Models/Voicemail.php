<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Voicemail extends Model
{
    use AnnouncesInboxChanges;

    protected $fillable = ['organization_id', 'conversation_id', 'call_id', 'extension_id', 'emergency', 'recording_sid', 'recording_url', 'audio_path', 'duration', 'transcript', 'from', 'heard_at', 'crm_activity_id'];

    protected function casts(): array
    {
        return ['heard_at' => 'datetime', 'emailed_at' => 'datetime', 'emergency' => 'boolean'];
    }

    /**
     * The recording as MP3 bytes: the app's own copy when there is one (Telnyx), otherwise fetched from the provider (Twilio).
     */
    public function audioContent(): string
    {
        return $this->audio_path && Storage::disk('local')->exists($this->audio_path)
            ? Storage::disk('local')->get($this->audio_path)
            : $this->organization->telephony()->recordingAudio($this->recording_url);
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
