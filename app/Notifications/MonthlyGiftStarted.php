<?php

namespace App\Notifications;

use App\Models\RecurringGift;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Confirms a new monthly gift with the donor's link to change the card or cancel. Sent when the CRM, not
 * this app, sends receipts (the app's own receipt already carries the link).
 */
class MonthlyGiftStarted extends Notification
{
    use Queueable;

    public function __construct(public RecurringGift $gift) {}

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

        return (new MailMessage)
            ->subject("Your monthly gift to {$gift->organization->name}")
            ->greeting($gift->donor_name ? "Dear {$gift->donor_name}," : 'Thank you!')
            ->line("Thank you for your monthly gift of {$gift->amountForDisplay()} to {$gift->organization->name}.")
            ->line('The next one is on '.$gift->next_charge_on->format('F j, Y').'. Your tax receipt comes separately.')
            ->action('Change your card or cancel', $gift->manageUrl());
    }
}
