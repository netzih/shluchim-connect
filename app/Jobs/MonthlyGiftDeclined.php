<?php

namespace App\Jobs;

use App\Models\Donation;
use App\Models\RecurringGift;
use App\Notifications\MonthlyGiftProblem;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * Tells a monthly donor their card was declined, with the link to update it: either when it will be tried
 * again, or that the gift is paused until they do.
 */
class MonthlyGiftDeclined implements ShouldQueue
{
    use Queueable;

    public function __construct(public RecurringGift $gift, public Donation $donation) {}

    public function handle(): void
    {
        $gift = $this->gift->fresh('organization');

        if (! $gift || blank($gift->donor_email)) {
            return;
        }

        Notification::route('mail', [$gift->donor_email => $gift->donor_name])->notify(new MonthlyGiftProblem($gift, $this->donation->fresh()));
    }
}
