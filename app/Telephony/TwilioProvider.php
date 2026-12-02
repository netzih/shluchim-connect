<?php

namespace App\Telephony;

use App\Models\Organization;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Twilio\Http\Client as HttpClient;
use Twilio\Jwt\AccessToken;
use Twilio\Jwt\Grants\VoiceGrant;
use Twilio\Rest\Client;
use Twilio\Security\RequestValidator;

/**
 * Talks to an organization's own Twilio account.
 */
class TwilioProvider implements TelephonyProvider
{
    public const KEY = 'twilio';

    public function __construct(private Organization $organization) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return 'Twilio';
    }

    public function client(): Client
    {
        // Tests can bind a fake Twilio HTTP client; production uses the SDK's default cURL client.
        $httpClient = app()->bound(HttpClient::class) ? app(HttpClient::class) : null;

        return new Client($this->organization->twilio_account_sid, $this->organization->twilio_auth_token, httpClient: $httpClient);
    }

    public function verify(): string
    {
        return $this->client()->api->v2010->accounts($this->organization->twilio_account_sid)->fetch()->friendlyName;
    }

    public function voiceNumbers(): array
    {
        $numbers = [];

        foreach ($this->client()->incomingPhoneNumbers->read([], 100) as $number) {
            if ($number->capabilities?->getVoice()) {
                $numbers[$number->sid] = PhoneNumber::labelWithName($number->phoneNumber, $number->friendlyName);
            }
        }

        return $numbers;
    }

    public function phoneNumberFor(string $numberId): string
    {
        return $this->client()->incomingPhoneNumbers($numberId)->fetch()->phoneNumber;
    }

    public function activateVoice(): void
    {
        $this->client()->incomingPhoneNumbers($this->organization->twilio_number_sid)->update([
            'voiceUrl' => $this->organization->webhookUrl('voice.incoming'),
            'voiceMethod' => 'POST',
            'statusCallback' => $this->organization->webhookUrl('voice.status'),
            'statusCallbackMethod' => 'POST',
        ]);

        $this->organization->update(['voice_active' => true]);
    }

    /**
     * Detaches the number from this app. Calls then get Twilio's default "not configured" response.
     */
    public function deactivateVoice(): void
    {
        $this->client()->incomingPhoneNumbers($this->organization->twilio_number_sid)->update([
            'voiceUrl' => '',
            'statusCallback' => '',
        ]);

        $this->organization->update(['voice_active' => false]);
    }

    public function activateSms(): void
    {
        $this->client()->incomingPhoneNumbers($this->organization->twilio_number_sid)->update([
            'smsUrl' => $this->organization->webhookUrl('sms.incoming'),
            'smsMethod' => 'POST',
        ]);

        $this->organization->update(['sms_active' => true]);
    }

    public function deactivateSms(): void
    {
        $this->client()->incomingPhoneNumbers($this->organization->twilio_number_sid)->update(['smsUrl' => '']);

        $this->organization->update(['sms_active' => false]);
    }

    public function sendSms(string $to, string $body): string
    {
        return $this->client()->messages->create($to, [
            'from' => $this->organization->phone_number,
            'body' => $body,
            'statusCallback' => $this->organization->webhookUrl('sms.status'),
        ])->sid;
    }

    public function ringStaffForOutboundCall(string $staffPhone, int $callId): string
    {
        $query = ['call' => $callId];

        return $this->client()->calls->create($staffPhone, $this->organization->phone_number, [
            'url' => $this->organization->webhookUrl('outbound.answer', $query),
            'method' => 'POST',
            'timeout' => 30,
            'statusCallback' => $this->organization->webhookUrl('outbound.status', $query),
            'statusCallbackMethod' => 'POST',
        ])->sid;
    }

    public function callToRecord(string $to, string $slot): void
    {
        $this->client()->calls->create($to, $this->organization->phone_number, [
            'url' => $this->organization->webhookUrl('record.start', ['slot' => $slot]),
            'method' => 'POST',
        ]);
    }

    public function callToPreview(string $to, string $state): void
    {
        $this->client()->calls->create($to, $this->organization->phone_number, [
            'url' => $this->organization->webhookUrl('voice.preview', array_filter(['as' => $state])),
            'method' => 'POST',
        ]);
    }

    /**
     * Creates, once per organization, the API key and TwiML app that in-app calling needs.
     */
    public function ensureBrowserCalling(): void
    {
        $organization = $this->organization;

        if (! $organization->twilio_api_key_sid || ! $organization->twilio_api_key_secret) {
            $key = $this->client()->newKeys->create(['friendlyName' => 'Shluchim Connect in-app calling']);
            $organization->forceFill(['twilio_api_key_sid' => $key->sid, 'twilio_api_key_secret' => $key->secret]);
        }

        if (! $organization->twilio_twiml_app_sid) {
            $app = $this->client()->applications->create([
                'friendlyName' => 'Shluchim Connect in-app calling',
                'voiceUrl' => $organization->webhookUrl('browser.connect'),
                'voiceMethod' => 'POST',
                'statusCallback' => $organization->webhookUrl('browser.status'),
                'statusCallbackMethod' => 'POST',
            ]);
            $organization->forceFill(['twilio_twiml_app_sid' => $app->sid]);
        }

        $organization->save();
    }

    public function browserCallingToken(User $user): array
    {
        $this->ensureBrowserCalling();
        $organization = $this->organization;

        $grant = new VoiceGrant;
        $grant->setOutgoingApplicationSid($organization->twilio_twiml_app_sid);
        $grant->setIncomingAllow(false);

        $token = new AccessToken(
            $organization->twilio_account_sid,
            $organization->twilio_api_key_sid,
            $organization->twilio_api_key_secret,
            3600,
            self::browserIdentity($user),
        );
        $token->addGrant($grant);

        return ['provider' => self::KEY, 'token' => $token->toJWT(), 'expires_in' => 3600];
    }

    public static function browserIdentity(User $user): string
    {
        return "user-{$user->id}";
    }

    public function browserCallUser(Request $request): ?User
    {
        return preg_match('/^client:user-(\d+)$/', (string) $request->input('From'), $match)
            ? $this->organization->users()->whereKey((int) $match[1])->first()
            : null;
    }

    public function isRecordingUrl(string $url): bool
    {
        return str_starts_with($url, 'https://api.twilio.com/');
    }

    public function recordingAudio(string $recordingUrl): string
    {
        return Http::withBasicAuth($this->organization->twilio_account_sid, $this->organization->twilio_auth_token)
            ->timeout(30)
            ->retry(3, 1000)
            ->get($recordingUrl.'.mp3')
            ->throw()
            ->body();
    }

    public function mediaContent(string $url): array
    {
        $response = Http::withBasicAuth($this->organization->twilio_account_sid, $this->organization->twilio_auth_token)
            ->timeout(30)
            ->get($url)
            ->throw();

        return ['body' => $response->body(), 'content_type' => $response->header('Content-Type') ?: null];
    }

    public function validWebhook(Request $request): bool
    {
        if (blank($this->organization->twilio_auth_token)) {
            return false;
        }

        return (new RequestValidator($this->organization->twilio_auth_token))->validate(
            (string) $request->header('X-Twilio-Signature'),
            $request->fullUrl(),
            $request->post(),
        );
    }

    public function recordAttributes(): array
    {
        return [];
    }

    /**
     * Twilio's <Record> transcription: American English only, billed per minute on the organization's Twilio account.
     */
    public function transcriptionAttributes(string $callbackUrl): array
    {
        return ['transcribe' => 'true', 'transcribeCallback' => $callbackUrl];
    }

    /**
     * Twilio skips transcribing recordings of two minutes or more.
     */
    public function maxTranscribedSeconds(): ?int
    {
        return 119;
    }
}
