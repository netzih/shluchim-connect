<?php

namespace App\Jobs;

use App\Models\Voicemail;
use App\Notifications\VoicemailReceived;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Emails a voicemail to members who asked for voicemail emails ("all", or "emergency" for the emergency mailbox).
 * Dispatched when the recording is ready and again when its transcript arrives; whichever runs first sends it.
 */
class EmailVoicemailAlert implements ShouldQueue
{
    use Queueable;

    /**
     * Larger recordings are linked rather than attached, to stay well under email size limits.
     */
    public const MAX_ATTACHMENT_BYTES = 8 * 1024 * 1024;

    public function __construct(public Voicemail $voicemail) {}

    public function handle(): void
    {
        $voicemail = $this->voicemail->fresh(['organization', 'conversation', 'extension']);

        if (! $voicemail) {
            return;
        }

        $recipients = $voicemail->organization->users()
            ->wherePivotIn('email_voicemails', $voicemail->emergency ? ['all', 'emergency'] : ['all'])
            ->get();

        if ($recipients->isEmpty()) {
            return;
        }

        // Claim it, so the copy dispatched for the transcript doesn't send a second email.
        if (Voicemail::whereKey($voicemail->getKey())->whereNull('emailed_at')->update(['emailed_at' => now()]) === 0) {
            return;
        }

        Notification::send($recipients, new VoicemailReceived($voicemail, $this->attachableAudio($voicemail)));
    }

    private function attachableAudio(Voicemail $voicemail): ?string
    {
        try {
            $audio = $voicemail->audioContent();
        } catch (Throwable $exception) {
            Log::warning('Could not fetch voicemail audio for email', ['voicemail' => $voicemail->id, 'error' => $exception->getMessage()]);

            return null;
        }

        return strlen($audio) <= self::MAX_ATTACHMENT_BYTES ? $audio : null;
    }
}
