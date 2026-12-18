<?php

namespace App\Jobs;

use App\Models\Donation;
use App\Notifications\DonationReceipt;
use App\Notifications\MonthlyGiftStarted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Everything after a gift goes through: the gift goes to the CRM, it shows in the donor's conversation,
 * the donor gets a thank-you text with the CRM's receipt link (held until after Shabbos like every
 * automated text), and the app emails the receipt when the organization chose that.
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
        $thanksByText = $conversation && $donation->source !== 'monthly';

        // The CRM first, so the thank-you text can link to the CRM's receipt page. If the CRM can't be
        // reached, the text goes without the link and the gift is synced on the queue's retries.
        $receiptNeedsName = false;
        if ($thanksByText) {
            try {
                $sync = new SyncDonationToCrm($donation);
                app()->call([$sync, 'handle']);
                $receiptNeedsName = $sync->receiptNeedsName;
            } catch (Throwable $exception) {
                report($exception);
                SyncDonationToCrm::dispatch($donation);
            }
            $donation->refresh();
        } else {
            SyncDonationToCrm::dispatch($donation);
        }

        // Later months of a monthly gift get their receipt, without a text or an unread conversation each month.
        if ($thanksByText) {
            $conversation->recordInbound("💝 Donation {$donation->amountForDisplay()}", needsReply: false);

            if ($organization->sms_active && $organization->sms_outbound_enabled && ! $conversation->isOptedOut()) {
                SendAutomatedText::dispatch($conversation, $this->thanks($donation, $emailsReceipt, $receiptNeedsName), 'donation_thanks');
            }
        }

        if ($emailsReceipt && Donation::whereKey($donation->getKey())->whereNull('receipt_sent_at')->update(['receipt_sent_at' => now()]) === 1) {
            Notification::route('mail', [$donation->donor_email => $donation->donor_name])->notify(new DonationReceipt($donation));
        }

        if ($donation->source !== 'monthly' && $donation->recurring_gift_id && ! $emailsReceipt && filled($donation->donor_email)) {
            Notification::route('mail', [$donation->donor_email => $donation->donor_name])->notify(new MonthlyGiftStarted($donation->recurringGift));
        }
    }

    /**
     * "Thank you for your $36 gift to Chabad House! Your receipt: https://… Reply STOP to opt out." When the
     * CRM has no name for the donor, the link asks them to add it, so the receipt is made out to them.
     */
    private function thanks(Donation $donation, bool $emailsReceipt, bool $receiptNeedsName): string
    {
        $thanks = "Thank you for your {$donation->amountForDisplay()}".($donation->recurring_gift_id ? ' monthly' : '')." gift to {$donation->organization->name}!";

        $receipt = match (true) {
            filled($donation->receipt_url) && $receiptNeedsName => " Add your name for your receipt: {$donation->receipt_url}",
            filled($donation->receipt_url) => " Your receipt: {$donation->receipt_url}",
            $emailsReceipt => ' Your receipt is on its way by email.',
            default => '',
        };

        return $thanks.$receipt.' Reply STOP to opt out.';
    }
}
