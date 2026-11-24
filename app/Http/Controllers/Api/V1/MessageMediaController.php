<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\Organization;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;

/**
 * Streams an MMS attachment, so media URLs never reach the browser. Uses the app's own copy when there is one
 * (Telnyx), otherwise fetches it with the organization's provider credentials (Twilio).
 */
class MessageMediaController extends Controller
{
    public function __invoke(Organization $organization, Message $message, int $index): Response
    {
        $item = $message->media[$index] ?? abort(404);

        if (! empty($item['path']) && Storage::disk('local')->exists($item['path'])) {
            $content = ['body' => Storage::disk('local')->get($item['path']), 'content_type' => null];
        } else {
            $content = $organization->telephony()->mediaContent($item['url']);
        }

        return response($content['body'], 200, [
            'Content-Type' => ($item['content_type'] ?? '') ?: ($content['content_type'] ?? 'application/octet-stream'),
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
