<?php

namespace App\Http\Controllers\Telephony;

use App\Enums\LineStatus;
use App\Http\Controllers\Controller;
use App\Jobs\EmailVoicemailAlert;
use App\Jobs\SendPushAlert;
use App\Jobs\StoreVoicemailAudio;
use App\Jobs\SyncVoicemailToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\SpecialDay;
use App\Models\Voicemail;
use App\Services\LineSchedule;
use App\Services\MissedCallFollowUp;
use App\Support\PhoneNumber;
use App\Telephony\TelnyxProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Twilio\TwiML\VoiceResponse;

/**
 * Builds the TwiML for each step of an inbound call: menu, forwarding with a whisper, and voicemail.
 */
class VoiceController extends Controller
{
    private const MAX_MENU_ATTEMPTS = 2;

    public function __construct(private LineSchedule $schedule) {}

    public function incoming(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;

        if (Conversation::isBlockedNumber($organization, $request->input('From'))) {
            $response->reject(['reason' => 'busy']);

            return $this->twiml($response);
        }

        $call = $this->callFor($request, $organization);

        switch ($this->schedule->statusAt($organization)) {
            case LineStatus::Shabbos:
                $call->update(['outcome' => 'shabbos']);
                $this->speak($response, $organization, 'shabbos', $organization->shabbosText());
                $response->hangup();
                break;

            case LineStatus::AfterHours:
                $call->update(['outcome' => 'after_hours']);
                $this->afterHoursPrompt($response, $organization);
                break;

            case LineStatus::Closed:
                $call->update(['outcome' => 'closed']);
                $this->afterHoursPrompt($response, $organization, $this->schedule->specialDayAt($organization));
                break;

            case LineStatus::Open:
                $this->menuPrompt($response, $organization, attempt: 1);
                break;
        }

        return $this->twiml($response);
    }

    public function menu(Request $request, Organization $organization): Response
    {
        $attempt = (int) $request->query('attempt', 1);
        $digits = $request->input('Digits');
        $response = new VoiceResponse;

        if ($digits === null || $digits === '') {
            if ($attempt >= self::MAX_MENU_ATTEMPTS) {
                $response->redirect($this->url('voicemail', $organization));
            } else {
                $this->menuPrompt($response, $organization, attempt: $attempt + 1);
            }

            return $this->twiml($response);
        }

        if ($digits === (string) $organization->voicemail_digit) {
            $response->redirect($this->url('voicemail', $organization));

            return $this->twiml($response);
        }

        if ($digits === (string) $organization->donate_digit && $organization->offersDonationsByPhone()) {
            $response->redirect($organization->webhookUrl('donate.start'));

            return $this->twiml($response);
        }

        $extension = $organization->extensions()->where('enabled', true)->where('digit', (int) $digits)->first();

        if (! $extension) {
            $this->say($response, $organization, 'Sorry, that is not a valid option.');

            if ($attempt >= self::MAX_MENU_ATTEMPTS) {
                $response->redirect($this->url('voicemail', $organization));
            } else {
                $this->menuPrompt($response, $organization, attempt: $attempt + 1, withGreeting: false);
            }

            return $this->twiml($response);
        }

        $call = $this->callFor($request, $organization);
        $call->update(['extension_id' => $extension->id]);

        $dial = $response->dial('', [
            'action' => $this->url('dial-done', $organization, ['extension' => $extension->id]),
            'timeout' => $organization->ring_timeout,
            'callerId' => $this->callerIdFor($request, $organization),
            'answerOnBridge' => 'true',
        ]);
        // Every phone in a ring group rings together; the first person to press 1 gets the call.
        foreach ($extension->phonesToRing() as $phone) {
            $dial->number($phone, [
                'url' => $this->url('whisper', $organization, ['call' => $call->id]),
            ]);
        }

        return $this->twiml($response);
    }

    /**
     * After hours: the donation key opens the donation menu, the emergency key rings the emergency number, and anything else (or nothing) goes to voicemail.
     */
    public function afterHoursKey(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $digits = (string) $request->input('Digits');

        if ($digits !== '' && $digits === (string) $organization->donate_digit && $organization->offersDonationsByPhone()) {
            $response->redirect($organization->webhookUrl('donate.start'));

            return $this->twiml($response);
        }

        if (! $organization->offersEmergencyLine() || $digits !== (string) $organization->emergency_digit) {
            $response->redirect($this->url('voicemail', $organization));

            return $this->twiml($response);
        }

        $call = $this->callFor($request, $organization);
        $call->update(['outcome' => 'emergency']);

        $this->say($response, $organization, 'Please hold while we connect you.');
        $dial = $response->dial('', [
            'action' => $this->url('dial-done', $organization),
            'timeout' => $organization->ring_timeout,
            'callerId' => $this->callerIdFor($request, $organization),
            'answerOnBridge' => 'true',
        ]);
        $dial->number($organization->emergency_phone, [
            'url' => $this->url('whisper', $organization, ['call' => $call->id, 'emergency' => 1]),
        ]);

        return $this->twiml($response);
    }

    /**
     * Plays to the staff member who answered, so a personal voicemail or a missed press sends the caller to the org's voicemail.
     */
    public function whisper(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 6,
            'action' => $this->url('whisper-accept', $organization, ['call' => $request->query('call')]),
        ]);
        $this->say($gather, $organization, $organization->whisperText(emergency: $request->boolean('emergency')));
        $response->hangup();

        return $this->twiml($response);
    }

    public function whisperAccept(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;

        if ($request->input('Digits') !== '1') {
            $response->hangup();

            return $this->twiml($response);
        }

        $organization->calls()->whereKey((int) $request->query('call'))->update(['accepted' => true, 'outcome' => 'answered']);

        // An empty response bridges the two calls.
        return $this->twiml($response);
    }

    public function dialDone(Request $request, Organization $organization): Response
    {
        $call = $this->callFor($request, $organization);
        $response = new VoiceResponse;

        if ($call->accepted) {
            $response->hangup();

            return $this->twiml($response);
        }

        $response->redirect($this->url('voicemail', $organization, ['extension' => $request->query('extension')]));

        return $this->twiml($response);
    }

    public function voicemail(Request $request, Organization $organization): Response
    {
        $call = $this->callFor($request, $organization);
        $extension = $this->extensionFromQuery($request, $organization);

        // An emergency nobody picked up stays marked as one in the call log.
        if (! in_array($call->outcome, ['shabbos', 'answered', 'emergency'], true)) {
            $call->update(['outcome' => 'voicemail']);
        }

        $response = new VoiceResponse;

        if ($call->outcome === 'emergency') {
            $this->say($response, $organization, $organization->emergencyVoicemailText());
        } else {
            $this->speak($response, $organization, 'voicemail', $organization->voicemailPromptText($extension));
        }

        $response->record([
            'action' => $this->url('voicemail-done', $organization),
            'maxLength' => $organization->voicemail_max_seconds,
            'playBeep' => 'true',
            'trim' => 'trim-silence',
            'finishOnKey' => '#',
            'recordingStatusCallback' => $this->url('recording', $organization, array_filter(['extension' => $extension?->id])),
            'recordingStatusCallbackEvent' => 'completed',
            ...$organization->telephony()->recordAttributes(),
            ...($organization->transcribe_voicemails ? $organization->telephony()->transcriptionAttributes($this->url('transcription', $organization)) : []),
        ]);
        $this->say($response, $organization, 'We did not receive a message. Goodbye.');
        $response->hangup();

        return $this->twiml($response);
    }

    public function voicemailDone(Request $request, Organization $organization): Response
    {
        $response = new VoiceResponse;
        $this->say($response, $organization, 'Thank you. Your message has been received. Goodbye.');
        $response->hangup();

        return $this->twiml($response);
    }

    /**
     * The provider posts here once the recording file is ready.
     */
    public function recording(Request $request, Organization $organization): Response
    {
        $duration = (int) $request->input('RecordingDuration', 0);

        if ($request->input('RecordingStatus', 'completed') === 'completed' && $duration >= 2) {
            $call = $organization->calls()->where('call_sid', $request->input('CallSid'))->first();
            $conversation = $call?->from && PhoneNumber::toE164($call->from) ? Conversation::forPhone($organization, PhoneNumber::toE164($call->from)) : null;

            $voicemail = Voicemail::firstOrCreate(
                ['recording_sid' => $request->input('RecordingSid')],
                [
                    'organization_id' => $organization->id,
                    'call_id' => $call?->id,
                    'extension_id' => $this->extensionFromQuery($request, $organization)?->id,
                    'emergency' => $call?->outcome === 'emergency',
                    'recording_url' => $request->input('RecordingUrl'),
                    'duration' => $duration,
                    'transcript' => Cache::pull(self::transcriptCacheKey($organization, (string) $request->input('RecordingSid'))),
                    'from' => $call?->from,
                    'conversation_id' => $conversation?->id,
                ],
            );

            if ($voicemail->wasRecentlyCreated && $conversation) {
                $conversation->recordInbound(($voicemail->emergency ? '🚨 Emergency voicemail' : '🎙 Voicemail').' ('.gmdate('i:s', $duration).')');

                // Give the transcript time to arrive so the CRM note includes it.
                SyncVoicemailToCrm::dispatch($voicemail)->delay($this->awaitsTranscript($organization, $voicemail) ? now()->addMinutes(2) : null);
            }

            if ($voicemail->wasRecentlyCreated) {
                if ($organization->telephony_provider === TelnyxProvider::KEY) {
                    // Telnyx recording links expire ten minutes after the call, so keep a copy right away.
                    dispatch(new StoreVoicemailAudio($voicemail))->afterResponse();
                }

                dispatch(SendPushAlert::forVoicemail($voicemail))->afterResponse();

                // Emergencies go out right away; other messages wait briefly so the email can include the transcript.
                EmailVoicemailAlert::dispatch($voicemail)->delay(! $voicemail->emergency && $this->awaitsTranscript($organization, $voicemail) ? now()->addMinutes(2) : null);
            }
        }

        return response('', 204);
    }

    /**
     * The provider posts the voicemail's text here when transcription is on. It usually arrives after the recording
     * callback; when it comes first, the text waits in the cache for recording() to pick up.
     */
    public function transcription(Request $request, Organization $organization): Response
    {
        $text = trim((string) $request->input('TranscriptionText'));
        $recordingSid = (string) $request->input('RecordingSid');

        if ($request->input('TranscriptionStatus') !== 'completed' || $text === '' || $recordingSid === '') {
            return response('', 204);
        }

        $voicemail = $organization->voicemails()->where('recording_sid', $recordingSid)->first();

        if (! $voicemail) {
            Cache::put(self::transcriptCacheKey($organization, $recordingSid), $text, now()->addHour());

            return response('', 204);
        }

        if ($voicemail->transcript === null) {
            $voicemail->update(['transcript' => $text]);

            // Same tag as the first alert, so the notification on the phone is replaced with one that shows the words.
            dispatch(SendPushAlert::forVoicemail($voicemail))->afterResponse();
            EmailVoicemailAlert::dispatch($voicemail);
        }

        return response('', 204);
    }

    public function status(Request $request, Organization $organization, MissedCallFollowUp $followUp): Response
    {
        $organization->calls()->where('call_sid', $request->input('CallSid'))->update(array_filter([
            'status' => $request->input('CallStatus'),
            'duration' => $request->input('CallDuration'),
        ], fn ($value) => $value !== null));

        if ($request->input('CallStatus') === 'completed') {
            $call = $organization->calls()->where('call_sid', $request->input('CallSid'))->first();

            if ($call) {
                $followUp->handle($call->setRelation('organization', $organization));
            }
        }

        return response('', 204);
    }

    /**
     * "Call me to hear it": plays a staff member what callers hear, without logging a call or taking key presses.
     * `as` picks the menu, the after-hours message or the Shabbos message; without it, whatever plays right now.
     */
    public function preview(Request $request, Organization $organization): Response
    {
        $state = LineStatus::tryFrom((string) $request->query('as')) ?? $this->schedule->statusAt($organization);
        $response = new VoiceResponse;

        $this->say($response, $organization, match ($state) {
            LineStatus::Open => 'Here is what callers hear during office hours.',
            LineStatus::AfterHours => 'Here is what callers hear after hours.',
            LineStatus::Closed => 'Here is what callers hear today, while the office is closed.',
            LineStatus::Shabbos => 'Here is what callers hear on Shabbos and Yom Tov.',
        });
        $response->pause(['length' => 1]);

        switch ($state) {
            case LineStatus::Shabbos:
                $this->speak($response, $organization, 'shabbos', $organization->shabbosText());
                break;

            case LineStatus::AfterHours:
            case LineStatus::Closed:
                $this->speakClosedMessage($response, $organization, $state === LineStatus::Closed ? $this->schedule->specialDayAt($organization) : null);

                if ($organization->offersDonationsByPhone()) {
                    $this->say($response, $organization, "To make a donation, press {$organization->donate_digit}.");
                }

                if ($organization->offersEmergencyLine()) {
                    $this->say($response, $organization, $organization->emergencyPromptText());
                } else {
                    $this->speak($response, $organization, 'voicemail', $organization->voicemailPromptText());
                }
                break;

            case LineStatus::Open:
                $holiday = $this->schedule->specialGreetingAt($organization);

                if ($holiday) {
                    $this->speakSpecialDay($response, $organization, $holiday);
                } else {
                    $this->speak($response, $organization, 'greeting', $organization->greetingText());
                }

                if ($holiday || $organization->menu_reads_options || (blank($organization->greeting) && ! $organization->greeting_audio)) {
                    $this->say($response, $organization, $this->menuOptionsText($organization));
                }
                break;
        }

        $response->pause(['length' => 1]);
        $this->say($response, $organization, 'That is the end of the preview. Goodbye.');
        $response->hangup();

        return $this->twiml($response);
    }

    private static function transcriptCacheKey(Organization $organization, string $recordingSid): string
    {
        return "voicemail-transcript:{$organization->id}:{$recordingSid}";
    }

    private function awaitsTranscript(Organization $organization, Voicemail $voicemail): bool
    {
        $limit = $organization->telephony()->maxTranscribedSeconds();

        return $organization->transcribe_voicemails
            && $voicemail->transcript === null
            && ($limit === null || $voicemail->duration <= $limit);
    }

    /**
     * The after-hours message, then voicemail. With an emergency line, callers can press its key during or right after the message.
     */
    private function afterHoursPrompt(VoiceResponse $response, Organization $organization, ?SpecialDay $closure = null): void
    {
        $offersDonations = $organization->offersDonationsByPhone();

        if (! $organization->offersEmergencyLine() && ! $offersDonations) {
            $this->speakClosedMessage($response, $organization, $closure);
            $response->redirect($this->url('voicemail', $organization));

            return;
        }

        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 5,
            'action' => $this->url('after-hours-key', $organization),
            'actionOnEmptyResult' => 'true',
        ]);
        $this->speakClosedMessage($gather, $organization, $closure);

        if ($offersDonations) {
            $this->say($gather, $organization, "To make a donation, press {$organization->donate_digit}.");
        }

        $this->say($gather, $organization, $organization->offersEmergencyLine()
            ? $organization->emergencyPromptText()
            : 'Otherwise, stay on the line to leave a message.');

        // Telnyx moves on here when nothing is pressed (see redirectWhenNothingPressed).
        $response->redirect($this->url('after-hours-key', $organization));
    }

    /**
     * The after-hours message, or a closed day's own message when the office is closed for a special day.
     */
    private function speakClosedMessage(object $verb, Organization $organization, ?SpecialDay $closure): void
    {
        if ($closure) {
            $this->speakSpecialDay($verb, $organization, $closure);
        } else {
            $this->speak($verb, $organization, 'after_hours', $organization->afterHoursText());
        }
    }

    private function speakSpecialDay(object $verb, Organization $organization, SpecialDay $day): void
    {
        if ($day->audioUrl()) {
            $verb->play($day->audioUrl());
        } else {
            $this->say($verb, $organization, $day->messageText($organization));
        }
    }

    /**
     * Plays the menu. When the organization's greeting already lists the options ("menu_reads_options" off),
     * the greeting is the whole menu and is replayed on each attempt. Otherwise the app reads the options after it.
     */
    private function menuPrompt(VoiceResponse $response, Organization $organization, int $attempt, bool $withGreeting = true): void
    {
        $gather = $response->gather([
            'numDigits' => 1,
            'timeout' => 5,
            'action' => $this->url('menu', $organization, ['attempt' => $attempt]),
            'actionOnEmptyResult' => 'true',
        ]);

        $holiday = $this->schedule->specialGreetingAt($organization);

        // A holiday greeting replaces the usual one and doesn't list the options, so the app reads them after it.
        if ($holiday) {
            if ($withGreeting && $attempt === 1) {
                $this->speakSpecialDay($gather, $organization, $holiday);
            }

            $this->say($gather, $organization, $this->menuOptionsText($organization));
            $this->redirectWhenNothingPressed($response, $organization, $attempt);

            return;
        }

        $hasCustomGreeting = filled($organization->greeting) || $organization->greeting_audio;

        if (! $organization->menu_reads_options && $hasCustomGreeting) {
            $this->speak($gather, $organization, 'greeting', $organization->greetingText());
            $this->redirectWhenNothingPressed($response, $organization, $attempt);

            return;
        }

        if ($withGreeting && $attempt === 1) {
            $this->speak($gather, $organization, 'greeting', $organization->greetingText());
        }

        $this->say($gather, $organization, $this->menuOptionsText($organization));
        $this->redirectWhenNothingPressed($response, $organization, $attempt);
    }

    /**
     * "To reach Rabbi Mendel, press 1. … To leave a message, press 0."
     */
    private function menuOptionsText(Organization $organization): string
    {
        $options = [];

        foreach ($organization->extensions()->where('enabled', true)->get() as $extension) {
            $options[] = "To reach {$extension->name}, press {$extension->digit}.";
        }

        if ($organization->offersDonationsByPhone()) {
            $options[] = "To make a donation, press {$organization->donate_digit}.";
        }

        $options[] = "To leave a message, press {$organization->voicemail_digit}.";

        return implode(' ', $options);
    }

    /**
     * Twilio posts an empty result to the Gather action (actionOnEmptyResult), so it never gets here. Telnyx has
     * no such option and moves on to the next verb, so this sends it to the same place with no digits.
     */
    private function redirectWhenNothingPressed(VoiceResponse $response, Organization $organization, int $attempt): void
    {
        $response->redirect($this->url('menu', $organization, ['attempt' => $attempt]));
    }

    /**
     * Plays the organization's recording for this message if there is one, otherwise reads the text.
     */
    private function speak(object $verb, Organization $organization, string $slot, string $text): void
    {
        $audio = $organization->audioUrl($slot);

        if ($audio) {
            $verb->play($audio);
        } else {
            $this->say($verb, $organization, $text);
        }
    }

    private function callFor(Request $request, Organization $organization): Call
    {
        return Call::firstOrCreate(
            ['call_sid' => (string) $request->input('CallSid')],
            [
                'organization_id' => $organization->id,
                'from' => $request->input('From'),
                'to' => $request->input('To'),
                'status' => $request->input('CallStatus'),
            ],
        );
    }

    private function callerIdFor(Request $request, Organization $organization): ?string
    {
        $from = (string) $request->input('From');

        if ($organization->caller_id_mode === 'caller' && preg_match('/^\+[1-9]\d{7,14}$/', $from)) {
            return $from;
        }

        return $organization->phone_number;
    }

    private function extensionFromQuery(Request $request, Organization $organization): ?Extension
    {
        $id = $request->query('extension');

        return $id ? $organization->extensions()->whereKey((int) $id)->first() : null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function url(string $step, Organization $organization, array $query = []): string
    {
        return $organization->webhookUrl("voice.{$step}", $query);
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
