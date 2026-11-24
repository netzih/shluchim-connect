<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Twilio\TwiML\VoiceResponse;

/**
 * "Record by phone": the phone provider calls a staff member, who records a message that callers will hear.
 */
class RecordingController extends Controller
{
    public function start(Organization $organization, string $slot): Response
    {
        $this->ensureSlot($slot);
        $label = strtolower(Organization::RECORDABLE[$slot]);

        $response = new VoiceResponse;
        $response->say("After the tone, record your {$label}. Press pound when you are done.");
        $response->record([
            'action' => $organization->webhookUrl('record.done', ['slot' => $slot]),
            'maxLength' => 120,
            'finishOnKey' => '#',
            'playBeep' => 'true',
            'trim' => 'trim-silence',
            ...$organization->telephony()->recordAttributes(),
        ]);
        $response->say('We did not hear anything. Goodbye.');

        return $this->twiml($response);
    }

    public function done(Request $request, Organization $organization, string $slot): Response
    {
        $this->ensureSlot($slot);
        $recordingUrl = (string) $request->input('RecordingUrl');
        $response = new VoiceResponse;

        if ($recordingUrl === '' || (int) $request->input('RecordingDuration', 0) < 1) {
            $response->say('We did not get a recording. Goodbye.');

            return $this->twiml($response);
        }

        $response->say('Here is your recording.');
        $response->play($recordingUrl);
        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 8,
            'action' => $organization->webhookUrl('record.confirm', ['slot' => $slot, 'recording' => $recordingUrl]),
        ]);
        $gather->say('To save it, press 1. To record again, press 2.');
        $response->say('Nothing was saved. Goodbye.');

        return $this->twiml($response);
    }

    public function confirm(Request $request, Organization $organization, string $slot): Response
    {
        $this->ensureSlot($slot);
        $response = new VoiceResponse;

        if ($request->input('Digits') === '2') {
            $response->redirect($organization->webhookUrl('record.start', ['slot' => $slot]));

            return $this->twiml($response);
        }

        if ($request->input('Digits') !== '1') {
            $response->say('Nothing was saved. Goodbye.');

            return $this->twiml($response);
        }

        $provider = $organization->telephony();
        $recordingUrl = (string) $request->query('recording');
        abort_unless($provider->isRecordingUrl($recordingUrl), 422);

        $audio = $provider->recordingAudio($recordingUrl);

        $path = "audio/{$organization->uuid}/{$slot}-".now()->format('YmdHis').'.mp3';
        Storage::disk('public')->put($path, $audio);

        $column = "{$slot}_audio";
        $previous = $organization->{$column};
        $organization->update([$column => $path]);

        if ($previous && $previous !== $path) {
            Storage::disk('public')->delete($previous);
        }

        $response->say('Saved. Callers will hear it from now on. Goodbye.');

        return $this->twiml($response);
    }

    private function ensureSlot(string $slot): void
    {
        abort_unless(array_key_exists($slot, Organization::RECORDABLE), 404);
    }

    private function twiml(VoiceResponse $response): Response
    {
        return response((string) $response, 200, ['Content-Type' => 'text/xml']);
    }
}
