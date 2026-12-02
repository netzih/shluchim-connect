<?php

namespace App\Services;

use App\Jobs\SyncMessageToCrm;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use RuntimeException;

/**
 * Sends a reply from the organization's number, enforcing opt-outs and the outbound switch.
 */
class MessageSender
{
    public const MAX_LENGTH = 1600;

    public function send(Conversation $conversation, string $body, User $sender): Message
    {
        return $this->deliver($conversation, $body, ['sent_by_user_id' => $sender->id]);
    }

    /**
     * A text nobody typed, labeled with what sent it (for example "missed_call").
     */
    public function sendAutomated(Conversation $conversation, string $body, string $automation): Message
    {
        return $this->deliver($conversation, $body, ['automation' => $automation]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function deliver(Conversation $conversation, string $body, array $attributes): Message
    {
        $organization = $conversation->organization;

        if (! $organization->sms_outbound_enabled) {
            throw new RuntimeException('Replies are turned off until texting registration (A2P 10DLC) is approved.');
        }

        if ($conversation->isOptedOut()) {
            throw new RuntimeException('This person replied STOP. They have to text START before you can message them again.');
        }

        $sid = $organization->telephony()->sendSms($conversation->phone, $body);

        $message = $conversation->messages()->create([
            'organization_id' => $organization->id,
            'direction' => 'outbound',
            'body' => $body,
            'provider_sid' => $sid,
            'status' => 'queued',
            ...$attributes,
        ]);

        // An announcement goes to everyone on the list; it shouldn't move each of their conversations to the top.
        if (($attributes['automation'] ?? null) !== Announcements::AUTOMATION) {
            $conversation->recordOutbound($body, byStaff: isset($attributes['sent_by_user_id']));
        }
        SyncMessageToCrm::dispatch($message);

        return $message;
    }
}
