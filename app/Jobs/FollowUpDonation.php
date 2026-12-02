<?php

namespace App\Jobs;

use App\Models\Donation;
use App\Notifications\DonationReceipt;
use App\Notifications\MonthlyGiftStarted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Everything after a gift goes through: it shows in the donor's conversation, the donor gets a thank-you
 * text (held until after Shabbos like every automated text), the app emails the receipt when the
 * organization chose that, and the gift goes to the CRM.
 */
class FollowUpDonation implements ShouldQueue
{
    use Queueable;

    public function __construct(public Donation $donation) {}

    public function handle(): void
    {
        $donation = $this->donation->fresh(['organization', 'conversation']);

        if (! $donation || ! $donation->succeeded()) {
            return;
        }

        $organization = $donation->organization;
        $conversation = $donation->conversation;
        $emailsReceipt = $organization->receipt_sender === 'app' && filled($donation->donor_email);

        // Later months of a monthly gift get their receipt, without a text or an unread conversation each month.
        if ($conversation && $donation->source !== 'monthly') {
            $conversation->recordInbound("💝 Donation {$donation->amountForDisplay()}", needsReply: false);

            if ($organization->sms_active && $organization->sms_outbound_enabled && ! $conversation->isOptedOut()) {
                SendAutomatedText::dispatch(
                    $conversation,
                    "Thank you for your {$donation->amountForDisplay()}".($donation->recurring_gift_id ? ' monthly' : '')." gift to {$organization->name}!".($emailsReceipt ? ' Your receipt is on its way by email.' : ''),
                    'donation_thanks',
                );
            }
        }

        if ($emailsReceipt && Donation::whereKey($donation->getKey())->whereNull('receipt_sent_at')->update(['receipt_sent_at' => now()]) === 1) {
            Notification::route('mail', [$donation->donor_email => $donation->donor_name])->notify(new DonationReceipt($donation));
        }

        if ($donation->source !== 'monthly' && $donation->recurring_gift_id && ! $emailsReceipt && filled($donation->donor_email)) {
            Notification::route('mail', [$donation->donor_email => $donation->donor_name])->notify(new MonthlyGiftStarted($donation->recurringGift));
        }

        SyncDonationToCrm::dispatch($donation);
    }
}
