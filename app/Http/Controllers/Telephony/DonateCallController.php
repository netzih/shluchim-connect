<?php

namespace App\Http\Controllers\Telephony;

use App\Http\Controllers\Controller;
use App\Jobs\SendAutomatedText;
use App\Models\Conversation;
use App\Models\Organization;
use App\Services\Donations;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Twilio\TwiML\VoiceResponse;

/**
 * The "make a donation" option in the phone menu: press 1 for a donate link by text, or (with a Twilio Pay
 * Connector) press 2 to key in an amount and a card. Card digits are collected by Twilio's <Pay> and sent
 * straight to the connector, so they never reach this app.
 */
class DonateCallController extends Controller
{
    private const MAX_DOLLARS = 25_000;

    public function start(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;

        if (! $organization->takesDonations()) {
            $response->redirect($organization->webhookUrl('voice.voicemail'));

            return $this->twiml($response);
        }

        $options = [];

        if ($this->canText($request, $organization)) {
            $options[] = 'To receive a secure donation link by text message, press 1. Message and data rates may apply.';
        }

        if ($organization->takesCardsByPhone()) {
            $options[] = 'To give now with a credit card, press 2.';
        }

        // E.g. no card entry, and this caller's number can't get texts: say so and start the call over (the menu, or the after-hours message).
        if ($options === []) {
            $this->say($response, $organization, 'Sorry, we cannot take a donation on this call.');
            $response->redirect($organization->webhookUrl('voice.incoming'));

            return $this->twiml($response);
        }

        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 6,
            'action' => $this->url('choice', $organization),
            'actionOnEmptyResult' => 'true',
        ]);
        $this->say($gather, $organization, "Thank you for supporting {$organization->name}. ".implode(' ', $options));
        $response->redirect($this->url('choice', $organization));

        return $this->twiml($response);
    }

    public function choice(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $digit = (string) $request->input('Digits');

        if ($digit === '1' && $this->canText($request, $organization)) {
            $conversation = Conversation::forPhone($organization, PhoneNumber::toE164($request->input('From')));
            SendAutomatedText::dispatch($conversation, "Thank you for calling! Give to {$organization->name} here: {$conversation->giveUrl()} Reply STOP to opt out.", 'donation');
            $this->say($response, $organization, 'We have sent a donation link to your phone. Thank you, and goodbye.');
            $response->hangup();

            return $this->twiml($response);
        }

        if ($digit === '2' && $organization->takesCardsByPhone()) {
            $this->askAmount($response, $organization);

            return $this->twiml($response);
        }

        $this->say($response, $organization, 'Thank you for calling. Goodbye.');
        $response->hangup();

        return $this->twiml($response);
    }

    public function amount(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $dollars = (int) preg_replace('/\D/', '', (string) $request->input('Digits'));

        if ($dollars < 1 || $dollars > self::MAX_DOLLARS) {
            $this->say($response, $organization, 'Sorry, that amount is not valid.');
            $this->askAmount($response, $organization);

            return $this->twiml($response);
        }

        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 6,
            'action' => $this->url('confirm', $organization, ['dollars' => $dollars]),
        ]);
        $this->say($gather, $organization, "You entered {$dollars} dollars. To continue, press 1. To change the amount, press 2.");
        $response->redirect($this->url('confirm', $organization, ['dollars' => $dollars]));

        return $this->twiml($response);
    }

    public function confirm(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $dollars = (int) $request->query('dollars');

        if ($request->input('Digits') !== '1' || $dollars < 1 || $dollars > self::MAX_DOLLARS || ! $organization->takesCardsByPhone()) {
            $this->askAmount($response, $organization);

            return $this->twiml($response);
        }

        $this->say($response, $organization, 'Please enter your card number, followed by the pound key.');
        $response->pay([
            'paymentConnector' => $organization->phone_pay_connector,
            'chargeAmount' => number_format($dollars, 2, '.', ''),
            'currency' => 'usd',
            'description' => "Donation to {$organization->name}",
            'postalCode' => 'true',
            'securityCode' => 'true',
            'maxAttempts' => 2,
            'action' => $this->url('paid', $organization, ['dollars' => $dollars]),
        ]);

        return $this->twiml($response);
    }

    public function paid(Request $request, Organization $organization, Donations $donations): Response
    {
        $response = new VoiceResponse;
        $dollars = (int) $request->query('dollars');
        $chargeId = (string) $request->input('PaymentConfirmationCode');

        if ($request->input('Result') !== 'success' || $chargeId === '') {
            $this->say($response, $organization, 'Sorry, the payment did not go through, and your card was not charged.');

            if ($this->canText($request, $organization)) {
                $response->redirect($this->url('start', $organization));
            } else {
                $response->hangup();
            }

            return $this->twiml($response);
        }

        $phone = PhoneNumber::toE164($request->input('From'));
        $call = $organization->calls()->where('call_sid', $request->input('CallSid'))->first();

        $donations->recordPhoneGift(
            organization: $organization,
            conversation: $phone ? Conversation::forPhone($organization, $phone) : null,
            callId: $call?->id,
            amountCents: $dollars * 100,
            chargeId: $chargeId,
            brand: $request->input('PaymentCardType') ? ucfirst((string) $request->input('PaymentCardType')) : null,
            last4: preg_match('/(\d{4})$/', (string) $request->input('PaymentCardNumber'), $m) ? $m[1] : null,
        );
        $call?->update(['outcome' => 'donation']);

        $this->say($response, $organization, "Thank you! Your donation of {$dollars} dollars was received. Goodbye.");
        $response->hangup();

        return $this->twiml($response);
    }

    private function askAmount(VoiceResponse $response, Organization $organization): void
    {
        $gather = $response->gather([
            'finishOnKey' => '#',
            'timeout' => 10,
            'action' => $this->url('amount', $organization),
            'actionOnEmptyResult' => 'true',
        ]);
        $this->say($gather, $organization, 'Please enter the amount of your donation in whole dollars, then press the pound key.');
        $response->redirect($this->url('amount', $organization));
    }

    /**
     * Texting a link needs replies turned on and a caller number that can receive texts.
     */
    private function canText(Request $request, Organization $organization): bool
    {
        $phone = PhoneNumber::toE164($request->input('From'));

        return $organization->sms_active && $organization->sms_outbound_enabled && PhoneNumber::isCallable($phone)
            && ! Conversation::where('organization_id', $organization->id)->where('phone', $phone)->whereNotNull('opted_out_at')->exists();
    }

    private function url(string $step, Organization $organization, array $query = []): string
    {
        return $organization->webhookUrl("donate.{$step}", $query);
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
