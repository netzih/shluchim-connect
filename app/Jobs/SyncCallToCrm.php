<?php

namespace App\Jobs;

use App\Crm\ContactMatcher;
use App\Crm\CrmManager;
use App\Models\Call;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Logs an outgoing call as a CRM activity once the other person's phone was dialed. Safe to run more than once.
 */
class SyncCallToCrm implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public Call $call) {}

    public function uniqueId(): string
    {
        return (string) $this->call->id;
    }

    public function handle(ContactMatcher $matcher): void
    {
        $call = $this->call->fresh(['conversation', 'organization', 'user']);

        if (! $call || $call->crm_activity_id || ! $call->conversation || ! $call->reachedTheOtherPerson()) {
            return;
        }

        $crm = CrmManager::for($call->organization);

        if (! $crm) {
            return;
        }

        $conversation = $matcher->match($call->conversation, $crm);

        if ($conversation->crm_match_status !== 'matched') {
            return;
        }

        $call->forceFill(['crm_activity_id' => $crm->logCall($call, $conversation->crm_contact_id)])->save();
    }
}
