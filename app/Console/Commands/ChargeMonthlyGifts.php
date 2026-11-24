<?php

namespace App\Console\Commands;

use App\Enums\LineStatus;
use App\Models\RecurringGift;
use App\Services\Donations;
use App\Services\LineSchedule;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('donations:charge-monthly')]
#[Description('Charge the monthly gifts that are due, skipping organizations that are closed for Shabbos or Yom Tov')]
class ChargeMonthlyGifts extends Command
{
    public function handle(Donations $donations, LineSchedule $schedule): int
    {
        $charged = 0;

        // The widest date anywhere; each gift is checked against its organization's own date below.
        RecurringGift::query()
            ->where('status', 'active')
            ->whereDate('next_charge_on', '<=', now()->addDay()->toDateString())
            ->with('organization')
            ->chunkById(100, function ($gifts) use ($donations, $schedule, &$charged): void {
                foreach ($gifts as $gift) {
                    $organization = $gift->organization;

                    if ($gift->next_charge_on->toDateString() > now($organization->timezone)->toDateString()) {
                        continue;
                    }

                    // Not on Shabbos or Yom Tov; the next hourly run after havdalah picks it up.
                    if ($schedule->statusAt($organization) === LineStatus::Shabbos) {
                        continue;
                    }

                    if ($donations->chargeMonthly($gift)?->succeeded()) {
                        $charged++;
                    }
                }
            });

        $this->info("Charged {$charged} monthly gifts.");

        return self::SUCCESS;
    }
}
