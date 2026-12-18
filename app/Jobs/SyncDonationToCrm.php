<?php

namespace App\Jobs;

use App\Crm\ContactMatcher;
use App\Crm\CrmManager;
use App\Models\Donation;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Records a gift in the CRM on the donor's contact, adding a donor the CRM doesn't know yet, and keeps the
 * CRM's receipt link for the thank-you text. Safe to run more than once.
 */
class SyncDonationToCrm implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * Set by handle(): the CRM has no name for the donor, so the receipt page will ask for one.
     */
    public bool $receiptNeedsName = false;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public Donation $donation) {}

    public function uniqueId(): string
    {
        return (string) $this->donation->id;
    }

    public function handle(ContactMatcher $matcher): void
    {
        $donation = $this->donation->fresh(['conversation', 'organization']);

        if (! $donation || ! $donation->succeeded() || ! $donation->conversation || ($donation->crm_activity_id && $donation->receipt_url)) {
            return;
        }

        $crm = CrmManager::for($donation->organization);

        if (! $crm) {
            return;
        }

        if (! $donation->crm_activity_id) {
            $conversation = $matcher->match($donation->conversation, $crm);

            // Every gift gets a contact, so it has a receipt: an unknown caller is added with just their number
            // (and the name from the gift or caller ID, if there is one).
            if ($conversation->crm_match_status === 'unmatched') {
                $name = trim((string) ($donation->donor_name ?: $conversation->contact_name));
                $first = Str::before($name, ' ');
                $last = trim(Str::after($name, ' '));
                $contact = $crm->createContact($conversation->phone, $first, $last === $first ? '' : $last, $donation->donor_email ?: null);
                $conversation->forceFill(['crm_match_status' => 'matched', 'crm_contact_id' => $contact->id, 'contact_name' => $contact->name ?: $conversation->contact_name, 'crm_matched_at' => now()])->save();
            }

            if ($conversation->crm_match_status !== 'matched') {
                return;
            }

            $donation->forceFill([
                'crm_activity_id' => $crm->logDonation($donation, $conversation->crm_contact_id, $donation->organization->receipt_sender === 'crm'),
            ])->save();
        }

        if ($link = $crm->receiptLink($donation->crm_activity_id)) {
            $donation->forceFill(['receipt_url' => $link->url])->save();
            $this->receiptNeedsName = $link->needsName;
        }
    }
}
