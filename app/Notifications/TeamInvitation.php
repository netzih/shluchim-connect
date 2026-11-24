<?php

namespace App\Notifications;

use App\Models\Organization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells someone they were added to an organization's team. New accounts get a link to choose a password;
 * people who already have an account just get a link to sign in.
 */
class TeamInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Organization $organization,
        public string $invitedBy,
        public ?string $setPasswordUrl = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject("You've been added to {$this->organization->name}")
            ->greeting('Hello!')
            ->line("{$this->invitedBy} added you to the {$this->organization->name} team on Shluchim Connect, where you can answer texts, return calls and listen to voicemails.");

        if ($this->setPasswordUrl) {
            return $message
                ->action('Choose your password', $this->setPasswordUrl)
                ->line('This link expires in '.config('auth.passwords.users.expire').' minutes. After that, use "Forgot password" on the sign-in page to get a new one.');
        }

        return $message
            ->action('Open the inbox', route('inbox'))
            ->line('Sign in with the password you already use for Shluchim Connect.');
    }
}
