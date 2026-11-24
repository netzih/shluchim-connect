<?php

namespace App\Jobs;

use App\Crm\ContactMatcher;
use App\Crm\CrmManager;
use App\Models\Message;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;

/**
 * Logs a text in the CRM as part of a conversation activity. Texts with no more than
 * SESSION_GAP_MINUTES between them share one activity, which is rewritten with the full
 * transcript as each text arrives. Safe to run more than once: a logged message is skipped.
 */
class SyncMessageToCrm implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const SESSION_GAP_MINUTES = 240;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public Message $message) {}

    public function uniqueId(): string
    {
        return (string) $this->message->id;
    }

    public function handle(ContactMatcher $matcher): void
    {
        $message = $this->message->fresh(['conversation', 'organization']);

        if (! $message || $message->crm_activity_id) {
            return;
        }

        $crm = CrmManager::for($message->organization);

        if (! $crm) {
            return;
        }

        $conversation = $matcher->match($message->conversation, $crm);

        if ($conversation->crm_match_status !== 'matched') {
            return;
        }

        $session = $this->sessionAround($message);
        $existing = $session->pluck('crm_activity_id')->filter()->last();

        $activityId = $crm->logTextSession($session->all(), $conversation->crm_contact_id, $existing);

        Message::whereKey($session->modelKeys())->update(['crm_activity_id' => $activityId, 'crm_synced_at' => now()]);

        if ($message->isInbound() && $conversation->isOptedOut()) {
            $crm->markDoNotText($conversation->crm_contact_id);
        }
    }

    /**
     * The run of messages around this one with no gap longer than SESSION_GAP_MINUTES.
     *
     * @return Collection<int, Message>
     */
    private function sessionAround(Message $message): Collection
    {
        $all = $message->conversation->messages()->with('sentBy')->orderBy('created_at')->orderBy('id')->get();
        $index = $all->search(fn (Message $m): bool => $m->id === $message->id);
        $closeTogether = fn (int $a, int $b): bool => $all[$a]->created_at->diffInMinutes($all[$b]->created_at) <= self::SESSION_GAP_MINUTES;

        $start = $index;
        while ($start > 0 && $closeTogether($start - 1, $start)) {
            $start--;
        }

        $end = $index;
        while ($end < $all->count() - 1 && $closeTogether($end, $end + 1)) {
            $end++;
        }

        return $all->slice($start, $end - $start + 1)->values();
    }
}
