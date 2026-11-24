<?php

namespace App\Http\Resources;

use App\Models\Voicemail;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Voicemail
 */
class VoicemailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type' => 'voicemail',
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'from' => $this->from,
            'from_display' => PhoneNumber::display($this->from),
            'name' => $this->conversation?->contact_name,
            'mailbox' => $this->mailboxName(),
            'emergency' => $this->emergency,
            'duration' => $this->duration,
            'transcript' => $this->transcript,
            'audio_url' => route('voicemails.audio', $this->resource),
            'heard' => $this->heard_at !== null,
            'logged_in_crm' => $this->crm_activity_id !== null,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
