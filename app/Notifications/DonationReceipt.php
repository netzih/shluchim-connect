<?php

namespace App\Notifications;

use App\Models\Donation;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A tax receipt in the organization's name: legal name, EIN, the amount and date, and the statement that
 * no goods or services were given in return.
 */
class DonationReceipt extends Notification
{
    use Queueable;

    public function __construct(public Donation $donation) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $donation = $this->donation;
        $organization = $donation->organization;
        $legalName = $organization->legal_name ?: $organization->name;
        $date = $donation->created_at->setTimezone($organization->timezone)->format('F j, Y');

        $message = (new MailMessage)
            ->subject("Your donation receipt from {$legalName}")
            ->greeting($donation->donor_name ? "Dear {$donation->donor_name}," : 'Thank you!')
            ->line("Thank you for your generous gift to {$organization->name}.")
            ->line("**Amount:** {$donation->amountForDisplay()}")
            ->line("**Date:** {$date}");

        if ($card = $donation->cardForDisplay()) {
            $message->line("**Paid with:** {$card}");
        }

        if ($donation->dedication) {
            $message->line("**Dedication:** {$donation->dedication}");
        }

        $message->line('**Receipt number:** '.strtoupper(substr(str_replace('-', '', $donation->reference), 0, 10)))
            ->line('No goods or services were provided in exchange for this contribution.');

        if ($gift = $donation->recurringGift) {
            $message->line('This is part of your monthly gift. The next one is on '.$gift->next_charge_on->format('F j, Y').'.')
                ->action('Update your card or cancel', $gift->manageUrl());
        }

        if ($organization->ein) {
            $message->line("{$legalName} is a tax-exempt organization under section 501(c)(3) of the Internal Revenue Code. EIN: {$organization->ein}. Please keep this receipt for your tax records.");
        }

        return $message->salutation("With gratitude,\n{$legalName}");
    }
}
