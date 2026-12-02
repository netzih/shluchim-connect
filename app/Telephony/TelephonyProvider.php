<?php

namespace App\Telephony;

use App\Models\User;
use App\Models\Voicemail;
use Illuminate\Http\Request;

/**
 * An organization's own phone account (Twilio or Telnyx). Calls and texts reach the app through webhooks;
 * this is everything the app asks of the account in the other direction.
 */
interface TelephonyProvider
{
    /**
     * The value stored in organizations.telephony_provider and used in webhook URLs.
     */
    public function key(): string;

    /**
     * The provider's name as people know it, for settings and error messages.
     */
    public function name(): string;

    /**
     * Confirms the credentials work and returns a label for the account.
     */
    public function verify(): string;

    /**
     * @return array<string, string> provider number id => label
     */
    public function voiceNumbers(): array;

    /**
     * The E.164 number for one of the account's number ids.
     */
    public function phoneNumberFor(string $numberId): string;

    /**
     * Points the organization's number at this app's phone menu.
     */
    public function activateVoice(): void;

    public function deactivateVoice(): void;

    /**
     * Sends this organization's incoming texts to the app's inbox (never to a personal phone).
     */
    public function activateSms(): void;

    public function deactivateSms(): void;

    /**
     * @return string the provider's message id
     */
    public function sendSms(string $to, string $body): string;

    /**
     * Rings a staff member's own phone from the organization's number. When they answer and confirm,
     * they are connected to the person they're calling (see OutboundCallController).
     *
     * @return string the provider's call id
     */
    public function ringStaffForOutboundCall(string $staffPhone, int $callId): string;

    /**
     * Calls a staff member so they can record one of the organization's messages by phone.
     */
    public function callToRecord(string $to, string $slot): void;

    /**
     * Calls a staff member and plays what callers hear: the menu, the after-hours message or the Shabbos message.
     */
    public function callToPreview(string $to, string $state): void;

    /**
     * A short-lived token that lets this person place calls from the app as the organization.
     *
     * @return array{provider: string, token: string, expires_in: int}
     */
    public function browserCallingToken(User $user): array;

    /**
     * The staff member who placed an in-app call, from the caller the provider reports.
     */
    public function browserCallUser(Request $request): ?User;

    /**
     * Whether a URL is one of this provider's recording links, so the app never downloads from anywhere else.
     */
    public function isRecordingUrl(string $url): bool;

    /**
     * Downloads a recording (voicemail or a message recorded by phone) as MP3. Retries briefly, since a
     * recording can take a moment to become available after the caller hangs up.
     */
    public function recordingAudio(string $recordingUrl): string;

    /**
     * Downloads a picture or other attachment from an incoming text.
     *
     * @return array{body: string, content_type: ?string}
     */
    public function mediaContent(string $url): array;

    /**
     * Whether a webhook request really came from this organization's account.
     */
    public function validWebhook(Request $request): bool;

    /**
     * Extra attributes for a <Record> verb that differ between providers.
     *
     * @return array<string, string>
     */
    public function recordAttributes(): array;

    /**
     * <Record> attributes that turn on the provider's transcription and send the text to $callbackUrl.
     *
     * @return array<string, string>
     */
    public function transcriptionAttributes(string $callbackUrl): array;

    /**
     * The longest recording the provider will transcribe, or null for no limit.
     */
    public function maxTranscribedSeconds(): ?int;
}
