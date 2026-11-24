<?php

namespace App\Jobs;

use App\Enums\LineStatus;
use App\Models\Conversation;
use App\Services\Donations;
use App\Services\LineSchedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Charges a donor's saved card after they replied 1 to "Reply 1 to give $36…". Never charges on Shabbos or
 * Yom Tov: the job waits until after havdalah. A success is thanked by FollowUpDonation; a decline gets a
 * link to try another card.
 */
class ChargeTextGift implements ShouldQueue
{
    use Queueable;

    /**
     * Never retried: a second attempt could charge twice. On Shabbos a fresh job is scheduled instead.
     */
    public int $tries = 1;

    public function __construct(public Conversation $conversation, public int $amountCents) {}

    public function handle(Donations $donations, LineSchedule $schedule): void
    {
        $conversation = $this->conversation->fresh('organization');
        $organization = $conversation?->organization;

        if (! $conversation || ! $organization) {
            return;
        }

        if ($schedule->statusAt($organization) === LineStatus::Shabbos) {
            self::dispatch($conversation, $this->amountCents)->delay(now()->addSeconds(SendAutomatedText::SHABBOS_RECHECK_SECONDS));

            return;
        }

        $card = $conversation->savedCardForCurrentProcessor();

        if (! $card) {
            $this->reply($conversation, "We couldn't find your saved card. Give to {$organization->name} here: {$conversation->giveUrl($this->amountCents)}");

            return;
        }

        try {
            $donation = $donations->chargeSavedCard($card, $this->amountCents);
        } catch (RuntimeException $exception) {
            $this->reply($conversation, $exception->getMessage());

            return;
        }

        if ($donation->status === 'declined') {
            $this->reply($conversation, trim(($donation->donorMessage ?? 'Your card was declined.')." You can give with another card here: {$conversation->giveUrl($this->amountCents)}"));
        } elseif ($donation->status === 'unknown') {
            $this->reply($conversation, (string) $donation->donorMessage);
        }
    }

    private function reply(Conversation $conversation, string $body): void
    {
        SendAutomatedText::dispatch($conversation, $body, 'donation');
    }
}
