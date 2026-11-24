<?php

namespace App\Jobs;

use App\Models\Voicemail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Keeps the app's own copy of a voicemail recording, for providers whose recording links expire (Telnyx: ten
 * minutes after the call). Runs right after the webhook response; if that fails it retries on the queue,
 * which runs every minute, still well inside the link's lifetime.
 */
class StoreVoicemailAudio implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public Voicemail $voicemail) {}

    public function handle(): void
    {
        $voicemail = $this->voicemail->fresh('organization');

        if (! $voicemail || $voicemail->audio_path) {
            return;
        }

        try {
            $audio = $voicemail->organization->telephony()->recordingAudio($voicemail->recording_url);
        } catch (Throwable $exception) {
            // Run right after the response (no queue job yet): hand the retries to the queue.
            if (! $this->job) {
                report($exception);
                self::dispatch($voicemail)->delay(now()->addSeconds(30));

                return;
            }

            throw $exception;
        }

        $path = "voicemails/{$voicemail->organization->uuid}/{$voicemail->id}.mp3";
        Storage::disk('local')->put($path, $audio);
        $voicemail->update(['audio_path' => $path]);
    }
}
