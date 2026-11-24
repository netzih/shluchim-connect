<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Jobs\SyncCallToCrm;
use App\Models\Call;
use App\Models\Organization;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Twilio\TwiML\VoiceResponse;

/**
 * Click-to-call: the phone provider rings the staff member's phone from the organization's number, they press 1,
 * and it dials the other person showing the organization's number as caller ID.
 */
class OutboundCallController extends Controller
{
    /**
     * The staff member picked up. Ask for a key press so a voicemail greeting can't trigger the call.
     */
    public function answer(Organization $organization, Call $call): Response
    {
        $call->update(['outcome' => 'awaiting-confirmation']);

        $response = new VoiceResponse;
        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 8,
            'action' => $organization->webhookUrl('outbound.connect', ['call' => $call]),
            'method' => 'POST',
        ]);
        $this->say($gather, $organization, 'Press 1 to call '.$this->spokenName($call).'.');
        $this->say($response, $organization, 'No key was pressed. Goodbye.');
        $response->hangup();

        return $this->twiml($response);
    }

    public function connect(Request $request, Organization $organization, Call $call): Response
    {
        $response = new VoiceResponse;

        if ((string) $request->input('Digits') === '') {
            $response->hangup();

            return $this->twiml($response);
        }

        $call->update(['outcome' => 'dialing', 'accepted' => true]);

        $this->say($response, $organization, 'Connecting.');
        $dial = $response->dial('', [
            'callerId' => $organization->phone_number,
            'timeout' => 30,
            'action' => $organization->webhookUrl('outbound.done', ['call' => $call]),
            'method' => 'POST',
        ]);
        $dial->number($call->to);

        return $this->twiml($response);
    }

    /**
     * The other person's leg finished: record how it went and log it in the CRM.
     */
    public function done(Request $request, Organization $organization, Call $call): Response
    {
        $status = (string) $request->input('DialCallStatus', 'failed');

        $call->update([
            'outcome' => $status === 'completed' ? 'connected' : $status,
            'status' => $status,
            'duration' => (int) $request->input('DialCallDuration', 0),
        ]);

        SyncCallToCrm::dispatch($call);

        $response = new VoiceResponse;

        if ($status === 'busy') {
            $this->say($response, $organization, 'The line is busy. Goodbye.');
        } elseif ($status === 'no-answer') {
            $this->say($response, $organization, 'There was no answer. Goodbye.');
        } elseif ($status === 'failed') {
            $this->say($response, $organization, 'The call could not be completed. Goodbye.');
        }

        $response->hangup();

        return $this->twiml($response);
    }

    /**
     * The staff member's own leg ended. If it ended before dialing, note why.
     */
    public function status(Request $request, Organization $organization, Call $call): Response
    {
        if (! in_array($call->outcome, ['dialing', ...Call::OUTBOUND_REACHED], true)) {
            $call->update([
                'outcome' => $call->outcome === 'awaiting-confirmation' ? 'not-confirmed' : 'staff-missed',
            ]);
        }

        return response('', 204);
    }

    private function spokenName(Call $call): string
    {
        if ($call->conversation?->contact_name) {
            return $call->conversation->contact_name;
        }

        // Read the number in groups, e.g. "5 1 0, 5 5 5, 0 1 2 3".
        $digits = preg_replace('/^\+1/', '', (string) $call->to);
        $groups = strlen($digits) === 10 ? [substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6)] : [$digits];

        return implode(', ', array_map(fn (string $group): string => implode(' ', str_split($group)), $groups)) ?: PhoneNumber::display($call->to);
    }

    private function say(object $verb, Organization $organization, string $text): void
    {
        $verb->say($text, array_filter(['voice' => $organization->tts_voice]));
    }

    private function twiml(VoiceResponse $response): Response
    {
        return response((string) $response, 200, ['Content-Type' => 'text/xml']);
    }
}
