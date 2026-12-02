<?php

namespace App\Services;

use App\Jobs\SendPushAlert;
use App\Jobs\SyncMessageToCrm;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Support\PhoneNumber;

/**
 * Files incoming texts and delivery updates, whichever provider they came from.
 * Texts go to the inbox only, never to anyone's personal phone.
 */
class InboundMessages
{
    public function __construct(private TextToGive $textToGive, private Announcements $announcements) {}

    /**
     * Carrier-standard opt-out and opt-in keywords. Both providers also reply to these and block sending after STOP.
     */
    public const OPT_OUT = ['STOP', 'STOPALL', 'UNSUBSCRIBE', 'CANCEL', 'END', 'QUIT', 'REVOKE', 'OPTOUT'];

    public const OPT_IN = ['START', 'UNSTOP', 'YES'];

    /**
     * Records an incoming text once (providers may retry a webhook), then alerts staff and logs it in the CRM.
     *
     * @param  list<array{url: string, content_type: string, path?: string}>|null  $media
     */
    public function receive(Organization $organization, string $from, string $body, ?array $media, string $providerSid): Message
    {
        $from = PhoneNumber::toE164($from) ?? $from;
        $conversation = Conversation::forPhone($organization, $from);

        $message = Message::firstOrCreate(
            ['provider_sid' => $providerSid],
            [
                'organization_id' => $organization->id,
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'body' => $body,
                'media' => $media ?: null,
                'status' => 'received',
            ],
        );

        if ($message->wasRecentlyCreated && $conversation->isBlocked()) {
            // Kept for the record, but no inbox entry, alert, CRM note or text-to-give.
            $this->applyOptOutKeywords($conversation, $body);
        } elseif ($message->wasRecentlyCreated && $this->announcements->isJoinRequest($organization, $conversation, $body)) {
            $this->announcements->subscribe($conversation->setRelation('organization', $organization));
            $conversation->recordInbound($body, needsReply: false);
            SyncMessageToCrm::dispatch($message);
        } elseif ($message->wasRecentlyCreated) {
            $this->applyOptOutKeywords($conversation, $body);
            $conversation->recordInbound($body !== '' ? $body : '📎 Attachment');
            SyncMessageToCrm::dispatch($message);
            dispatch(SendPushAlert::forMessage($message))->afterResponse();
            $this->textToGive->handle($conversation->setRelation('organization', $organization), $body);
        }

        return $message;
    }

    /**
     * Delivery updates for texts the organization sent.
     */
    public function updateStatus(Organization $organization, string $providerSid, ?string $status, ?string $errorCode = null): void
    {
        $organization->messages()
            ->where('provider_sid', $providerSid)
            ->update(array_filter(['status' => $status, 'error_code' => $errorCode], fn ($value) => $value !== null));
    }

    private function applyOptOutKeywords(Conversation $conversation, string $body): void
    {
        $keyword = strtoupper(trim($body));

        if (in_array($keyword, self::OPT_OUT, true)) {
            $conversation->forceFill(['opted_out_at' => now(), 'subscribed_at' => null])->save();
        } elseif (in_array($keyword, self::OPT_IN, true) && $conversation->isOptedOut()) {
            $conversation->forceFill(['opted_out_at' => null])->save();
        }
    }
}
