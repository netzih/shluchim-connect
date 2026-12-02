<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Jobs\SyncCallToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Organization;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Twilio\TwiML\VoiceResponse;

/**
 * In-app calling: the staff member's browser or phone app is the caller, so there is one leg to the
 * person being called instead of two. Twilio sends the call here through the organization's TwiML app; Telnyx
 * through the credential connection the app signs in to.
 */
class BrowserCallController extends Controller
{
    public function connect(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $user = $organization->telephony()->browserCallUser($request);
        $to = PhoneNumber::toE164((string) $request->input('To'));

        if (! $user) {
            $response->say('This account cannot place calls for this organization.');
            $response->hangup();

            return $this->twiml($response);
        }

        if (! PhoneNumber::isCallable($to) || $to === $organization->phone_number) {
            $response->say('That number cannot be called. Only United States and Canadian numbers are allowed.');
            $response->hangup();

            return $this->twiml($response);
        }

        $conversation = Conversation::forPhone($organization, $to);

        $call = Call::firstOrCreate(
            ['call_sid' => (string) $request->input('CallSid')],
            [
                'organization_id' => $organization->id,
                'direction' => 'outbound',
                'from' => $organization->phone_number,
                'to' => $to,
                'user_id' => $user->id,
                'conversation_id' => $conversation->id,
                'outcome' => 'dialing',
                'accepted' => true,
            ],
        );

        $conversation->recordOutbound('📞 Outgoing call', byStaff: true);

        $dial = $response->dial('', [
            'callerId' => $organization->phone_number,
            'answerOnBridge' => true,
            'timeout' => 30,
            'action' => $organization->webhookUrl('outbound.done', ['call' => $call]),
            'method' => 'POST',
        ]);
        $dial->number($to);

        return $this->twiml($response);
    }

    /**
     * The in-app leg ended. If it ended while still dialing (the staff member hung up first), record that.
     */
    public function status(Request $request, Organization $organization): Response
    {
        $call = $organization->calls()->where('call_sid', (string) $request->input('CallSid'))->first();

        if ($call?->outcome === 'dialing') {
            $call->update(['outcome' => 'canceled', 'status' => 'canceled']);
            SyncCallToCrm::dispatch($call);
        }

        return response('', 204);
    }

    private function twiml(VoiceResponse $response): Response
    {
        return response((string) $response, 200, ['Content-Type' => 'text/xml']);
    }
}
