<?php

namespace App\Http\Controllers;

use App\Models\Voicemail;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Streams a voicemail recording to a signed-in member of its organization, so recording URLs never reach the browser.
 * Uses the app's own copy when there is one (Telnyx), otherwise fetches it from the provider (Twilio).
 */
class VoicemailAudioController extends Controller
{
    public function __invoke(Request $request, Voicemail $voicemail): Response
    {
        abort_unless($request->user()?->canAccessTenant($voicemail->organization), 403);

        $audio = $voicemail->audioContent();

        if (! $voicemail->heard_at) {
            $voicemail->update(['heard_at' => now()]);
        }

        return response($audio, 200, [
            'Content-Type' => 'audio/mpeg',
            'Content-Length' => (string) strlen($audio),
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
