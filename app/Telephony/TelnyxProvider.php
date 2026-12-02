<?php

namespace App\Telephony;

use App\Models\Organization;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Talks to an organization's own Telnyx account through the v2 REST API. Calls use TeXML, Telnyx's
 * TwiML-compatible markup, so the same voice controllers serve both providers.
 */
class TelnyxProvider implements TelephonyProvider
{
    public const KEY = 'telnyx';

    public const API = 'https://api.telnyx.com/v2';

    /**
     * Telnyx recommends rejecting signed webhooks older than five minutes.
     */
    private const SIGNATURE_TOLERANCE_SECONDS = 300;

    private const APP_NAME = 'Shluchim Connect';

    public function __construct(private Organization $organization) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return 'Telnyx';
    }

    public function verify(): string
    {
        $balance = $this->api()->get('balance')->throw()->json('data');

        return 'Telnyx account (balance '.($balance['balance'] ?? '?').' '.($balance['currency'] ?? '').')';
    }

    public function voiceNumbers(): array
    {
        $numbers = [];
        $rows = $this->api()->get('phone_numbers', ['page[size]' => 250, 'filter[status]' => 'active'])->throw()->json('data', []);

        foreach ($rows as $number) {
            $numbers[(string) $number['id']] = PhoneNumber::labelWithName($number['phone_number'], $number['customer_reference'] ?? null);
        }

        return $numbers;
    }

    public function phoneNumberFor(string $numberId): string
    {
        return (string) $this->api()->get("phone_numbers/{$numberId}")->throw()->json('data.phone_number');
    }

    public function activateVoice(): void
    {
        $this->ensureVoiceApplication();

        $this->api()->patch("phone_numbers/{$this->organization->telnyx_number_id}", [
            'connection_id' => $this->organization->telnyx_texml_app_id,
        ])->throw();

        $this->organization->update(['voice_active' => true]);
    }

    /**
     * Detaches the number from this app's TeXML application.
     */
    public function deactivateVoice(): void
    {
        $this->api()->patch("phone_numbers/{$this->organization->telnyx_number_id}", ['connection_id' => null])->throw();

        $this->organization->update(['voice_active' => false]);
    }

    public function activateSms(): void
    {
        $this->ensureMessagingProfile();

        $this->api()->patch("phone_numbers/{$this->organization->telnyx_number_id}/messaging", [
            'messaging_profile_id' => $this->organization->telnyx_messaging_profile_id,
        ])->throw();

        $this->organization->update(['sms_active' => true]);
    }

    public function deactivateSms(): void
    {
        $this->api()->patch("phone_numbers/{$this->organization->telnyx_number_id}/messaging", ['messaging_profile_id' => null])->throw();

        $this->organization->update(['sms_active' => false]);
    }

    public function sendSms(string $to, string $body): string
    {
        return (string) $this->api()->post('messages', [
            'from' => $this->organization->phone_number,
            'to' => $to,
            'text' => $body,
            'webhook_url' => $this->organization->webhookUrl('messaging'),
        ])->throw()->json('data.id');
    }

    public function ringStaffForOutboundCall(string $staffPhone, int $callId): string
    {
        $query = ['call' => $callId];

        return $this->placeCall($staffPhone, [
            'Url' => $this->organization->webhookUrl('outbound.answer', $query),
            'Timeout' => 30,
            'StatusCallback' => $this->organization->webhookUrl('outbound.status', $query),
        ]);
    }

    public function callToRecord(string $to, string $slot): void
    {
        $this->placeCall($to, ['Url' => $this->organization->webhookUrl('record.start', ['slot' => $slot])]);
    }

    public function callToPreview(string $to, string $state): void
    {
        $this->placeCall($to, ['Url' => $this->organization->webhookUrl('voice.preview', array_filter(['as' => $state]))]);
    }

    /**
     * In-app calling signs each person in with their own Telnyx credential (one browser per credential
     * receives calls, so they can't be shared). Browser calls are parked and handed to our TeXML URL,
     * which decides who to dial, just like Twilio's TwiML app.
     */
    public function browserCallingToken(User $user): array
    {
        $credentialId = $this->credentialFor($user);

        $response = $this->api()->accept('*/*')->post("telephony_credentials/{$credentialId}/token")->throw();
        $token = trim((string) ($response->json('data') ?? $response->body()), "\" \n");

        return ['provider' => self::KEY, 'token' => $token, 'expires_in' => 86400];
    }

    /**
     * Telnyx reports the caller of an in-app call by its credential's SIP username ("gencred…", sometimes as a SIP URI).
     */
    public function browserCallUser(Request $request): ?User
    {
        foreach (['From', 'FromSipUri', 'CallerId'] as $field) {
            if (preg_match('/^(?:sips?:)?([A-Za-z0-9_.-]+)(?:@|$)/', (string) $request->input($field), $match) && ! ctype_digit(ltrim($match[1], '+'))) {
                $user = $this->organization->users()->wherePivot('telnyx_sip_username', $match[1])->first();

                if ($user) {
                    return $user;
                }
            }
        }

        return null;
    }

    /**
     * Telnyx recording links are pre-signed and expire ten minutes after the call, so they're fetched without credentials.
     */
    /**
     * Telnyx keeps recordings in its own S3 buckets (or serves them from its API).
     */
    public function isRecordingUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return str_starts_with($url, 'https://')
            && ($host === 'amazonaws.com' || str_ends_with($host, '.amazonaws.com') || $host === 'telnyx.com' || str_ends_with($host, '.telnyx.com'));
    }

    public function recordingAudio(string $recordingUrl): string
    {
        if (! $this->isRecordingUrl($recordingUrl)) {
            throw new RuntimeException('Not a Telnyx recording link.');
        }

        return Http::timeout(30)->retry(3, 1000)->get($recordingUrl)->throw()->body();
    }

    public function mediaContent(string $url): array
    {
        $response = Http::timeout(30)->get($url)->throw();

        return ['body' => $response->body(), 'content_type' => $response->header('Content-Type') ?: null];
    }

    /**
     * Telnyx signs "{timestamp}|{raw body}" with Ed25519; the account's public key is in the Telnyx portal.
     */
    public function validWebhook(Request $request): bool
    {
        $publicKey = base64_decode((string) $this->organization->telnyx_public_key, true);
        $signature = base64_decode((string) $request->header('telnyx-signature-ed25519'), true);
        $timestamp = (string) $request->header('telnyx-timestamp');

        if ($publicKey === false || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > self::SIGNATURE_TOLERANCE_SECONDS) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($signature, "{$timestamp}|{$request->getContent()}", $publicKey);
    }

    /**
     * Telnyx records both sides in stereo unless told otherwise; voicemail only needs the caller.
     */
    public function recordAttributes(): array
    {
        return ['channels' => 'single'];
    }

    /**
     * Telnyx posts the same fields as Twilio (TranscriptionText, TranscriptionStatus, RecordingSid) as a form.
     */
    public function transcriptionAttributes(string $callbackUrl): array
    {
        return ['transcription' => 'true', 'transcriptionCallback' => $callbackUrl];
    }

    public function maxTranscribedSeconds(): ?int
    {
        return null;
    }

    /**
     * Creates, once per organization, the outbound voice profile (US and Canada only, like PhoneNumber::isCallable)
     * and the TeXML application that runs the phone menu and places outgoing calls.
     */
    public function ensureVoiceApplication(): void
    {
        $organization = $this->organization;

        if (! $organization->telnyx_outbound_profile_id) {
            $profile = $this->api()->post('outbound_voice_profiles', [
                'name' => self::APP_NAME." ({$organization->slug})",
                'whitelisted_destinations' => ['US', 'CA'],
            ])->throw()->json('data');
            $organization->forceFill(['telnyx_outbound_profile_id' => (string) $profile['id']])->save();
        }

        if (! $organization->telnyx_texml_app_id) {
            $app = $this->api()->post('texml_applications', [
                'friendly_name' => self::APP_NAME." ({$organization->slug})",
                'voice_url' => $organization->webhookUrl('voice.incoming'),
                'voice_method' => 'post',
                'status_callback' => $organization->webhookUrl('voice.status'),
                'status_callback_method' => 'post',
                'outbound' => ['outbound_voice_profile_id' => $organization->telnyx_outbound_profile_id],
            ])->throw()->json('data');
            $organization->forceFill(['telnyx_texml_app_id' => (string) $app['id']])->save();
        }
    }

    public function ensureMessagingProfile(): void
    {
        $organization = $this->organization;

        if ($organization->telnyx_messaging_profile_id) {
            return;
        }

        $profile = $this->api()->post('messaging_profiles', [
            'name' => self::APP_NAME." ({$organization->slug})",
            'webhook_url' => $organization->webhookUrl('messaging'),
            'webhook_api_version' => '2',
            'whitelisted_destinations' => ['US', 'CA'],
        ])->throw()->json('data');

        $organization->forceFill(['telnyx_messaging_profile_id' => (string) $profile['id']])->save();
    }

    /**
     * The credential connection that in-app calls sign in to. Outgoing calls are parked and sent to our TeXML URL.
     */
    public function ensureCredentialConnection(): void
    {
        $organization = $this->organization;

        if ($organization->telnyx_credential_connection_id) {
            return;
        }

        $this->ensureVoiceApplication();

        $connection = $this->api()->post('credential_connections', [
            'connection_name' => self::APP_NAME." in-app calling ({$organization->slug})",
            'user_name' => 'sc'.Str::lower(Str::random(20)),
            'password' => Str::password(32, symbols: false),
            'webhook_event_url' => $organization->webhookUrl('browser.connect'),
            'webhook_api_version' => 'texml',
            'outbound' => [
                'call_parking_enabled' => true,
                'outbound_voice_profile_id' => $organization->telnyx_outbound_profile_id,
            ],
        ])->throw()->json('data');

        $organization->forceFill(['telnyx_credential_connection_id' => (string) $connection['id']])->save();
    }

    private function credentialFor(User $user): string
    {
        $this->ensureCredentialConnection();
        $organization = $this->organization;
        $membership = $organization->users()->whereKey($user->id)->first()?->pivot
            ?? throw new RuntimeException('This person is not a member of the organization.');

        if ($membership->telnyx_credential_id) {
            return $membership->telnyx_credential_id;
        }

        $credential = $this->api()->post('telephony_credentials', [
            'connection_id' => $organization->telnyx_credential_connection_id,
            'name' => "user-{$user->id}",
        ])->throw()->json('data');

        $organization->users()->updateExistingPivot($user->id, [
            'telnyx_credential_id' => (string) $credential['id'],
            'telnyx_sip_username' => (string) $credential['sip_username'],
        ]);

        return (string) $credential['id'];
    }

    /**
     * Places a call from the organization's number through its TeXML application.
     *
     * @param  array<string, mixed>  $options  TeXML call parameters (Url, StatusCallback, Timeout, ...)
     * @return string the call id
     */
    private function placeCall(string $to, array $options): string
    {
        $this->ensureVoiceApplication();

        $response = $this->api()->post("texml/calls/{$this->organization->telnyx_texml_app_id}", [
            'To' => $to,
            'From' => $this->organization->phone_number,
            'Method' => 'POST',
            ...$options,
        ])->throw();

        return (string) ($response->json('call_sid') ?? $response->json('data.call_sid') ?? $response->json('sid'));
    }

    private function api(): PendingRequest
    {
        return Http::baseUrl(self::API)
            ->withToken((string) $this->organization->telnyx_api_key)
            ->acceptJson()
            ->asJson()
            ->timeout(30);
    }
}
