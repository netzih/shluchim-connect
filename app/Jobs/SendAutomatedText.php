<?php

namespace App\Jobs;

use App\Enums\LineStatus;
use App\Models\Conversation;
use App\Services\Announcements;
use App\Services\LineSchedule;
use App\Services\MessageSender;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Sends a text nobody typed (a missed-call follow-up, for example). On Shabbos and Yom Tov it waits and
 * tries again every 15 minutes, so it goes out after havdalah instead.
 */
class SendAutomatedText implements ShouldQueue
{
    use Queueable;

    public const SHABBOS_RECHECK_SECONDS = 900;

    public function __construct(public Conversation $conversation, public string $body, public string $automation) {}

    /**
     * Long enough to wait out a three-day Yom Tov.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addDays(4);
    }

    public function handle(LineSchedule $schedule, MessageSender $sender): void
    {
        $conversation = $this->conversation->fresh('organization');

        if (! $conversation) {
            return;
        }

        if ($schedule->statusAt($conversation->organization) === LineStatus::Shabbos) {
            $this->release(self::SHABBOS_RECHECK_SECONDS);

            return;
        }

        // An announcement waiting in the queue is dropped if the person left the list or announcements were turned off.
        if ($this->automation === Announcements::AUTOMATION && (! $conversation->subscribed_at || ! $conversation->organization->sendsAnnouncements())) {
            return;
        }

        try {
            $sender->sendAutomated($conversation, $this->body, $this->automation);
        } catch (RuntimeException) {
            // Texting was turned off or the person replied STOP while this waited. Nothing to send.
        }
    }
}
