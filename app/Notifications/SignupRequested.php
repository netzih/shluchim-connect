<?php

namespace App\Notifications;

use App\Models\SignupRequest;
use App\Support\PhoneNumber;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells whoever runs Connect that a Chabad house filled in the "Get started" form.
 */
class SignupRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public SignupRequest $signup) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $signup = $this->signup;

        $message = (new MailMessage)
            ->subject("Connect sign-up: {$signup->chabad_house}")
            ->replyTo($signup->email, $signup->name)
            ->greeting("{$signup->name} wants to set up Connect")
            ->line("Chabad house: {$signup->chabad_house}".($signup->city ? " ({$signup->city})" : ''))
            ->line("Email: {$signup->email}");

        if ($signup->phone) {
            $message->line('Phone: '.PhoneNumber::display($signup->phone));
        }

        if ($signup->message) {
            $message->line('They wrote: '.$signup->message);
        }

        return $message->line('Reply to this email to answer them.');
    }
}
