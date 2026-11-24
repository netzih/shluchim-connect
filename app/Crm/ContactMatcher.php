<?php

namespace App\Crm;

use App\Models\Conversation;

/**
 * Links a conversation to exactly one CRM contact, or flags it as unmatched or ambiguous for a person to sort out.
 */
class ContactMatcher
{
    /**
     * Re-check unmatched numbers at most this often, so contacts added to the CRM later get picked up.
     */
    private const RECHECK_MINUTES = 10;

    public function match(Conversation $conversation, CrmConnector $crm, bool $force = false): Conversation
    {
        $fresh = $conversation->crm_matched_at?->greaterThan(now()->subMinutes(self::RECHECK_MINUTES));

        if (! $force && ($conversation->crm_match_status === 'matched' || ($conversation->crm_match_status && $fresh))) {
            return $conversation;
        }

        $contacts = $crm->findContactsByPhone($conversation->phone);

        $conversation->forceFill(match (count($contacts)) {
            0 => ['crm_match_status' => 'unmatched', 'crm_contact_id' => null],
            1 => ['crm_match_status' => 'matched', 'crm_contact_id' => $contacts[0]->id, 'contact_name' => $contacts[0]->name],
            default => ['crm_match_status' => 'ambiguous', 'crm_contact_id' => null],
        })->forceFill(['crm_matched_at' => now()])->save();

        return $conversation;
    }
}
