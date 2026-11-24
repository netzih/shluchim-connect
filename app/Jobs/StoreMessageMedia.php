<?php

namespace App\Jobs;

use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Keeps the app's own copy of a text's attachments, for providers whose media links expire (Telnyx: 30 days).
 * Each item gets a "path" on the local disk; MessageMediaController serves that copy first.
 */
class StoreMessageMedia implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public Message $message) {}

    public function handle(): void
    {
        $message = $this->message->fresh('organization');

        if (! $message || ! $message->media) {
            return;
        }

        $media = $message->media;

        try {
            foreach ($media as $index => $item) {
                if (! empty($item['path'])) {
                    continue;
                }

                $content = $message->organization->telephony()->mediaContent($item['url']);
                $path = "media/{$message->organization->uuid}/{$message->id}-{$index}";
                Storage::disk('local')->put($path, $content['body']);
                $media[$index]['path'] = $path;
                $media[$index]['content_type'] = ($item['content_type'] ?? '') ?: (string) $content['content_type'];
            }
        } catch (Throwable $exception) {
            $message->update(['media' => $media]);

            // Run right after the response (no queue job yet): hand the retries to the queue.
            if (! $this->job) {
                report($exception);
                self::dispatch($message)->delay(now()->addSeconds(30));

                return;
            }

            throw $exception;
        }

        $message->update(['media' => $media]);
    }
}
