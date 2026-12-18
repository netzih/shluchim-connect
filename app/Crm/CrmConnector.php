<?php

namespace App\Crm;

use App\Models\Call;
use App\Models\Donation;
use App\Models\Message;
use App\Models\Voicemail;

/**
 * What the app needs from any CRM: find who a phone number belongs to, and log activity on that person.
 */
interface CrmConnector
{
    /**
     * Confirms the connection works and returns a short description, such as the site name.
     */
    public function testConnection(): string;

    /**
     * @return list<CrmContact> every live contact with this phone number
     */
    public function findContactsByPhone(string $e164): array;

    /**
     * Adds a person with this mobile number (and email, if given) and returns them.
     */
    public function createContact(string $e164, string $firstName, string $lastName, ?string $email = null): CrmContact;

    /**
     * Logs a run of texts with the contact as one activity and returns its ID. Pass the ID of the
     * activity already logged for this run to rewrite it with the full transcript instead.
     *
     * @param  list<Message>  $messages  oldest first, all from one conversation
     */
    public function logTextSession(array $messages, string $contactId, ?string $activityId = null): string;

    /**
     * Logs a voicemail on the contact and returns the CRM's activity ID.
     */
    public function logVoicemail(Voicemail $voicemail, string $contactId): string;

    /**
     * Logs an outgoing call on the contact and returns the CRM's activity ID.
     */
    public function logCall(Call $call, string $contactId): string;

    /**
     * Records a successful gift on the contact and returns the CRM's ID for it. With $sendReceipt, the CRM
     * emails its own receipt (only CiviCRM can).
     */
    public function logDonation(Donation $donation, string $contactId, bool $sendReceipt): string;

    /**
     * A link to the donor's receipt for a gift logged with logDonation(), shown on the CRM's own site, or
     * null when the CRM has none (for CiviCRM, without the Receipt Links extension).
     */
    public function receiptLink(string $crmDonationId): ?CrmReceiptLink;

    /**
     * Marks the contact as not wanting text messages.
     */
    public function markDoNotText(string $contactId): void;

    public function contactUrl(string $contactId): ?string;
}
