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
 * Records a gift in the CRM on the donor's contact. A donor the CRM doesn't know yet is added when the gift
 * came with a name and email. Safe to run more than once.
 */
class SyncDonationToCrm implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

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

        if (! $donation || $donation->crm_activity_id || ! $donation->succeeded() || ! $donation->conversation) {
            return;
        }

        $crm = CrmManager::for($donation->organization);

        if (! $crm) {
            return;
        }

        $conversation = $matcher->match($donation->conversation, $crm);

        if ($conversation->crm_match_status === 'unmatched' && filled($donation->donor_name) && filled($donation->donor_email)) {
            $first = Str::before(trim($donation->donor_name), ' ');
            $last = trim(Str::after(trim($donation->donor_name), ' '));
            $contact = $crm->createContact($conversation->phone, $first, $last === $first ? '' : $last, $donation->donor_email);
            $conversation->forceFill(['crm_match_status' => 'matched', 'crm_contact_id' => $contact->id, 'contact_name' => $contact->name, 'crm_matched_at' => now()])->save();
        }

        if ($conversation->crm_match_status !== 'matched') {
            return;
        }

        $donation->forceFill([
            'crm_activity_id' => $crm->logDonation($donation, $conversation->crm_contact_id, $donation->organization->receipt_sender === 'crm'),
        ])->save();
    }
}
