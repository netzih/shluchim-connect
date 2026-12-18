<?php

namespace App\Crm;

use App\Models\Conversation;
use App\Support\PhoneNumber;

/**
 * Links a conversation to exactly one CRM contact, or flags it as unmatched or ambiguous for a person to sort out.
 */
class ContactMatcher
{
    /**
     * Re-check numbers at most this often, so contacts added to the CRM later get picked up, and a matched
     * contact that was merged away (a donor naming themselves on their receipt page) or deleted is
     * replaced by whoever has the number now.
     */
    private const RECHECK_MINUTES = 10;

    public function match(Conversation $conversation, CrmConnector $crm, bool $force = false): Conversation
    {
        $fresh = $conversation->crm_matched_at?->greaterThan(now()->subMinutes(self::RECHECK_MINUTES));

        if (! $force && $conversation->crm_match_status && $fresh) {
            return $conversation;
        }

        $contacts = $crm->findContactsByPhone($conversation->phone);

        // A matched contact that still has the number stays, even when others share it and a person picked
        // this one.
        $current = $conversation->crm_match_status === 'matched'
            ? collect($contacts)->firstWhere('id', $conversation->crm_contact_id)
            : null;

        $conversation->forceFill(match (true) {
            $current !== null => ['contact_name' => $this->nameOf($current, $conversation)],
            count($contacts) === 0 => ['crm_match_status' => 'unmatched', 'crm_contact_id' => null],
            count($contacts) === 1 => ['crm_match_status' => 'matched', 'crm_contact_id' => $contacts[0]->id, 'contact_name' => $this->nameOf($contacts[0], $conversation)],
            default => ['crm_match_status' => 'ambiguous', 'crm_contact_id' => null],
        })->forceFill(['crm_matched_at' => now()])->save();

        return $conversation;
    }

    /**
     * The contact's name for the inbox. A contact known only by their number (named after it in the CRM)
     * keeps the name the conversation already has, such as the caller ID name.
     */
    private function nameOf(CrmContact $contact, Conversation $conversation): ?string
    {
        $name = trim($contact->name);

        return $name === '' || $name === PhoneNumber::display($conversation->phone) ? $conversation->contact_name : $name;
    }
}
