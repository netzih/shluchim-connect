<?php

namespace App\Notifications;

use App\Models\Donation;
use App\Models\RecurringGift;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MonthlyGiftProblem extends Notification
{
    use Queueable;

    public function __construct(public RecurringGift $gift, public ?Donation $donation) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $gift = $this->gift;
        $organization = $gift->organization;
        $paused = $gift->status === 'paused';
        $card = $gift->savedCard?->label() ?? 'your card';

        $message = (new MailMessage)
            ->subject($paused ? "Your monthly gift to {$organization->name} is paused" : "Your monthly gift to {$organization->name} didn't go through")
            ->greeting($gift->donor_name ? "Dear {$gift->donor_name}," : 'Hello,')
            ->line("We weren't able to charge your monthly gift of {$gift->amountForDisplay()} to {$card}.");

        $message = $paused
            ? $message->line('After several tries, the gift is paused. Please update your card to start it again.')
            : $message->line('We will try again on '.$gift->next_charge_on->format('F j').'. If your card has changed, you can update it now.');

        return $message
            ->action('Update your card', $gift->manageUrl())
            ->line("Thank you for supporting {$organization->name}.");
    }
}
