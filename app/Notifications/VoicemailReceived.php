<?php

namespace App\Notifications;

use App\Models\Voicemail;
use App\Support\PhoneNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails a new voicemail with the recording attached (when it could be fetched) and the transcript if there is one.
 * Sent from the EmailVoicemailAlert job, which is already queued, so this sends right away.
 */
class VoicemailReceived extends Notification
{
    use Queueable;

    public function __construct(public Voicemail $voicemail, public ?string $audio = null) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $voicemail = $this->voicemail;
        $organization = $voicemail->organization;
        $caller = $voicemail->conversation?->contact_name
            ?: (PhoneNumber::toE164($voicemail->from) ? PhoneNumber::display($voicemail->from) : 'Unknown caller');
        $mailbox = $voicemail->mailboxName();
        $when = $voicemail->created_at->setTimezone($organization->timezone)->format('D, M j \a\t g:i a');

        $message = (new MailMessage)
            ->subject(($voicemail->emergency ? '🚨 Emergency voicemail' : 'Voicemail')." from {$caller}")
            ->greeting(($voicemail->emergency ? 'Emergency voicemail' : 'New voicemail')." for {$organization->name}")
            ->line("**From:** {$caller}".($caller !== PhoneNumber::display($voicemail->from) && PhoneNumber::toE164($voicemail->from) ? ' ('.PhoneNumber::display($voicemail->from).')' : ''))
            ->line('**Mailbox:** '.($mailbox ?? 'General'))
            ->line("**When:** {$when} · ".gmdate('i:s', (int) $voicemail->duration));

        if ($voicemail->transcript) {
            $message->line("**Transcript:** “{$voicemail->transcript}”");
        }

        $message->action('Open in the inbox', url(($voicemail->conversation_id ? "/app/c/{$voicemail->conversation_id}" : '/app/voicemails')."?org={$organization->slug}"));

        if ($this->audio !== null) {
            $message->attachData($this->audio, "voicemail-{$voicemail->id}.mp3", ['mime' => 'audio/mpeg'])
                ->line('The recording is attached.');
        }

        return $message->line('You get these emails because you turned on voicemail emails under Alerts in the inbox.');
    }
}
