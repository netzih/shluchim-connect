<?php

namespace App\Jobs;

use App\Models\Message;
use App\Models\Organization;
use App\Models\PushSubscription;
use App\Models\Voicemail;
use App\Services\WebPushGateway;
use App\Support\PhoneNumber;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Alerts every member of an organization who turned alerts on for this kind of activity.
 * Dispatched after the response so Twilio isn't kept waiting, and so it doesn't wait on the queue worker.
 */
class SendPushAlert implements ShouldQueue
{
    use Queueable;

    /**
     * @param  'texts'|'voicemails'  $kind
     * @param  array{title: string, body: string, url: string, tag: string}  $alert
     */
    public function __construct(public int $organizationId, public string $kind, public array $alert) {}

    public static function forMessage(Message $message): self
    {
        $conversation = $message->conversation;
        $organization = $message->organization;

        return new self($organization->id, 'texts', [
            'title' => $conversation->contact_name ?: PhoneNumber::display($conversation->phone),
            'body' => Str::limit($message->body ?: '📎 Sent an attachment', 160),
            'url' => "/app/c/{$conversation->id}?org={$organization->slug}",
            'tag' => "message-{$message->id}",
        ]);
    }

    public static function forVoicemail(Voicemail $voicemail): self
    {
        $organization = $voicemail->organization;
        $conversation = $voicemail->conversation;
        $caller = $conversation?->contact_name ?: (PhoneNumber::toE164($voicemail->from) ? PhoneNumber::display($voicemail->from) : 'Unknown caller');
        $mailbox = $voicemail->mailboxName();

        return new self($organization->id, 'voicemails', [
            'title' => ($voicemail->emergency ? '🚨 Emergency voicemail' : 'Voicemail')." from {$caller}",
            'body' => ($mailbox ? "For {$mailbox} · " : '').gmdate('i:s', (int) $voicemail->duration)
                .($voicemail->transcript ? "\n“".Str::limit($voicemail->transcript, 140).'”' : ''),
            'url' => ($conversation ? "/app/c/{$conversation->id}" : '/app/voicemails')."?org={$organization->slug}",
            'tag' => "voicemail-{$voicemail->id}",
        ]);
    }

    public function handle(WebPushGateway $gateway): void
    {
        $organization = Organization::find($this->organizationId);

        if (! $organization || ! $gateway->isConfigured()) {
            return;
        }

        $subscriptions = PushSubscription::query()
            ->where("notify_{$this->kind}", true)
            ->whereHas('user.organizations', fn ($query) => $query->whereKey($organization->id))
            ->get();

        if ($subscriptions->isEmpty()) {
            return;
        }

        $expired = $gateway->send($subscriptions, [...$this->alert, 'badge' => self::unreadCount($organization)]);

        PushSubscription::whereIn('endpoint', $expired)->delete();
        PushSubscription::whereKey($subscriptions->modelKeys())->whereNotIn('endpoint', $expired)->update(['last_sent_at' => now()]);
    }

    /**
     * The number shown on the Home Screen icon: open conversations with unread activity.
     */
    public static function unreadCount(Organization $organization): int
    {
        return (int) $organization->conversations()->where('status', 'open')->sum('unread_count');
    }
}
