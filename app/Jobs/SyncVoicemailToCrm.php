<?php

namespace App\Jobs;

use App\Crm\ContactMatcher;
use App\Crm\CrmManager;
use App\Models\Voicemail;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Logs one voicemail as a CRM activity. Safe to run more than once.
 */
class SyncVoicemailToCrm implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public Voicemail $voicemail) {}

    public function uniqueId(): string
    {
        return (string) $this->voicemail->id;
    }

    public function handle(ContactMatcher $matcher): void
    {
        $voicemail = $this->voicemail->fresh(['conversation', 'organization', 'extension']);

        if (! $voicemail || $voicemail->crm_activity_id || ! $voicemail->conversation) {
            return;
        }

        $crm = CrmManager::for($voicemail->organization);

        if (! $crm) {
            return;
        }

        $conversation = $matcher->match($voicemail->conversation, $crm);

        if ($conversation->crm_match_status !== 'matched') {
            return;
        }

        $voicemail->forceFill([
            'crm_activity_id' => $crm->logVoicemail($voicemail, $conversation->crm_contact_id),
        ])->save();
    }
}
