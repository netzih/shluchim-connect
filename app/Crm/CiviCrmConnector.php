<?php

namespace App\Crm;

use App\Models\Call;
use App\Models\Donation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\Voicemail;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * CiviCRM through its APIv4 REST endpoint, authenticated with a user's API key (AuthX).
 */
class CiviCrmConnector implements CrmConnector
{
    public function __construct(private Organization $organization) {}

    public function testConnection(): string
    {
        $domain = $this->call('Domain', 'get', ['select' => ['name'], 'where' => [['is_active', '=', true]], 'limit' => 1]);

        return $domain[0]['name'] ?? 'CiviCRM';
    }

    public function findContactsByPhone(string $e164): array
    {
        $digits = preg_replace('/\D/', '', $e164);
        $candidates = array_values(array_unique(array_filter([
            $digits,
            str_starts_with($digits, '1') && strlen($digits) === 11 ? substr($digits, 1) : null,
        ])));

        $rows = $this->call('Phone', 'get', [
            'select' => ['contact_id', 'contact_id.display_name', 'contact_id.contact_type'],
            'where' => [
                ['phone_numeric', 'IN', $candidates],
                ['contact_id.is_deleted', '=', false],
            ],
            'limit' => 25,
        ]);

        $contacts = [];
        $individuals = [];

        foreach ($rows as $row) {
            $id = (string) $row['contact_id'];
            $contacts[$id] ??= new CrmContact($id, (string) ($row['contact_id.display_name'] ?? ''));

            if (($row['contact_id.contact_type'] ?? null) === 'Individual') {
                $individuals[$id] = $contacts[$id];
            }
        }

        // Texts come from people. When one person shares a number with organization or household
        // records (such as the shul's own record listing the rabbi's cell), that person is the match.
        if (count($contacts) > 1 && count($individuals) === 1) {
            return array_values($individuals);
        }

        return array_values($contacts);
    }

    public function createContact(string $e164, string $firstName, string $lastName, ?string $email = null): CrmContact
    {
        $chain = ['phone' => ['Phone', 'create', ['values' => [
            'contact_id' => '$id',
            'phone' => PhoneNumber::display($e164),
            'phone_type_id:name' => 'Mobile',
            'is_primary' => true,
        ]]]];

        if ($email) {
            $chain['email'] = ['Email', 'create', ['values' => ['contact_id' => '$id', 'email' => $email, 'is_primary' => true]]];
        }

        $values = ['contact_type' => 'Individual', 'first_name' => $firstName, 'last_name' => $lastName, 'source' => 'Shluchim Connect'];

        if (trim("{$firstName}{$lastName}") === '') {
            $values['display_name'] = $values['sort_name'] = $email ?: PhoneNumber::display($e164);
        }

        $created = $this->call('Contact', 'create', [
            'values' => $values,
            'chain' => $chain,
        ]);

        $id = $created[0]['id'] ?? throw new CrmException('CiviCRM did not return a contact ID.');

        return new CrmContact((string) $id, trim("{$firstName} {$lastName}"));
    }

    public function logTextSession(array $messages, string $contactId, ?string $activityId = null): string
    {
        $first = $messages[0];
        $conversation = $first->conversation;
        $name = $conversation->contact_name ?: PhoneNumber::display($conversation->phone);
        $count = count($messages);
        $subject = "Text conversation with {$name} ({$count} ".Str::plural('message', $count).')';
        $details = $this->transcript($messages, $name);

        if ($activityId) {
            $updated = $this->call('Activity', 'update', [
                'where' => [['id', '=', (int) $activityId]],
                'values' => ['subject' => Str::limit($subject, 250), 'details' => $details],
            ]);

            if ($updated !== []) {
                return $activityId;
            }
            // The activity was deleted in CiviCRM; start a new one.
        }

        return $this->createActivity(
            type: $first->isInbound() ? 'Inbound SMS' : 'SMS',
            subject: $subject,
            details: $details,
            contactId: $contactId,
            inbound: $first->isInbound(),
            occurredAt: $first->created_at,
        );
    }

    /**
     * @param  list<Message>  $messages
     */
    private function transcript(array $messages, string $contactName): string
    {
        $timezone = $this->organization->timezone;
        $firstDay = $messages[0]->created_at->copy()->setTimezone($timezone)->toDateString();

        return collect($messages)->map(function (Message $message) use ($timezone, $firstDay, $contactName): string {
            $at = $message->created_at->copy()->setTimezone($timezone);
            $time = $at->toDateString() === $firstDay ? $at->format('g:i a') : $at->format('D M j, g:i a');
            $sender = $message->isInbound() ? $contactName : ($message->sentBy?->name ?? $this->organization->name);

            $body = nl2br(e((string) $message->body));
            if ($message->media) {
                $body .= ($body === '' ? '' : '<br>').'['.count($message->media).' '.Str::plural('attachment', count($message->media)).']';
            }
            if (in_array($message->status, ['failed', 'undelivered'], true)) {
                $body .= ' <em>(not delivered)</em>';
            }

            return '<p><strong>'.e("{$time} · {$sender}").'</strong><br>'.$body.'</p>';
        })->implode("\n");
    }

    public function logVoicemail(Voicemail $voicemail, string $contactId): string
    {
        $who = $voicemail->mailboxName() ? " for {$voicemail->mailboxName()}" : '';

        return $this->createActivity(
            type: 'Phone Call',
            subject: "Voicemail{$who} (".gmdate('i:s', (int) $voicemail->duration).')',
            details: e("Voicemail left on {$this->organization->name}'s line{$who}. Listen in Shluchim Connect.")
                .($voicemail->transcript ? '<p>Transcript: “'.e($voicemail->transcript).'”</p>' : ''),
            contactId: $contactId,
            inbound: true,
            occurredAt: $voicemail->created_at,
        );
    }

    public function logCall(Call $call, string $contactId): string
    {
        $name = $call->conversation?->contact_name ?: PhoneNumber::display($call->to);
        $result = match ($call->outcome) {
            'connected' => gmdate('i:s', (int) $call->duration),
            'no-answer' => 'no answer',
            'busy' => 'busy',
            'canceled' => 'hung up before they answered',
            default => 'did not go through',
        };
        $by = $call->user?->name ? " by {$call->user->name}" : '';

        return $this->createActivity(
            type: 'Phone Call',
            subject: "Outgoing call to {$name} ({$result})",
            details: e("Called from {$this->organization->name}'s number{$by}."),
            contactId: $contactId,
            inbound: false,
            occurredAt: $call->created_at,
            durationMinutes: $call->outcome === 'connected' ? max(1, (int) ceil($call->duration / 60)) : null,
        );
    }

    public function markDoNotText(string $contactId): void
    {
        $this->call('Contact', 'update', [
            'where' => [['id', '=', (int) $contactId]],
            'values' => ['do_not_sms' => true],
        ]);
    }

    /**
     * A Completed contribution. For CiviCRM receipts it is created Pending and completed through APIv3's
     * completetransaction with is_email_receipt, the way CiviCRM's own payment processors send receipts.
     */
    public function logDonation(Donation $donation, string $contactId, bool $sendReceipt): string
    {
        $source = 'Shluchim Connect: '.strtolower(Donation::SOURCES[$donation->source] ?? $donation->source);

        $created = $this->call('Contribution', 'create', ['values' => array_filter([
            'contact_id' => (int) $contactId,
            'financial_type_id:name' => 'Donation',
            'total_amount' => number_format($donation->amount_cents / 100, 2, '.', ''),
            'currency' => 'USD',
            'receive_date' => $donation->created_at->copy()->setTimezone($this->organization->timezone)->format('Y-m-d H:i:s'),
            'contribution_status_id:name' => $sendReceipt ? 'Pending' : 'Completed',
            'payment_instrument_id:name' => 'Credit Card',
            'trxn_id' => $sendReceipt ? null : $donation->charge_id,
            'invoice_id' => $donation->reference,
            'source' => Str::limit($source, 255, ''),
            'contribution_note' => $donation->dedication,
            'pan_truncation' => $donation->card_last4,
        ], fn ($value): bool => $value !== null && $value !== '')]);

        $id = (string) ($created[0]['id'] ?? throw new CrmException('CiviCRM did not return a contribution ID.'));

        if ($sendReceipt) {
            $this->callV3('Contribution', 'completetransaction', [
                'id' => (int) $id,
                'trxn_id' => $donation->charge_id,
                'is_email_receipt' => 1,
                'receive_date' => $donation->created_at->copy()->setTimezone($this->organization->timezone)->format('Y-m-d H:i:s'),
            ]);
        }

        return $id;
    }

    /**
     * From the Receipt Links extension (org.chabadrichmond.receiptlinks), which signs the link with the
     * site key. Sites without it answer with an unknown-entity error, so there is no link. When the donor
     * has no name yet, the extension's page asks for it (needs_name).
     */
    public function receiptLink(string $crmDonationId): ?CrmReceiptLink
    {
        try {
            $links = $this->call('ReceiptLink', 'get', ['where' => [['contribution_id', '=', (int) $crmDonationId]]]);
        } catch (CrmException) {
            return null;
        }

        $url = $links[0]['url'] ?? null;

        return is_string($url) && str_starts_with($url, 'https://')
            ? new CrmReceiptLink($url, (bool) ($links[0]['needs_name'] ?? false))
            : null;
    }

    public function contactUrl(string $contactId): ?string
    {
        return rtrim((string) $this->organization->crm_url, '/').'/wp-admin/admin.php?page=CiviCRM&q=civicrm/contact/view&reset=1&cid='.urlencode($contactId);
    }

    /**
     * @param  string  $details  HTML
     */
    private function createActivity(string $type, string $subject, string $details, string $contactId, bool $inbound, mixed $occurredAt, ?int $durationMinutes = null): string
    {
        $orgContactId = $this->organization->crm_source_contact_id ?: null;
        $contact = (int) $contactId;

        $values = [
            'activity_type_id:name' => $type,
            'subject' => Str::limit($subject, 250),
            'details' => $details,
            'activity_date_time' => $occurredAt?->copy()->setTimezone($this->organization->timezone)->format('Y-m-d H:i:s'),
            'status_id:name' => 'Completed',
            'source_contact_id' => $inbound ? $contact : ($orgContactId ? (int) $orgContactId : $contact),
            'target_contact_id' => [$inbound && $orgContactId ? (int) $orgContactId : $contact],
        ];

        if ($durationMinutes !== null) {
            $values['duration'] = $durationMinutes;
        }

        $created = $this->call('Activity', 'create', ['values' => $values]);

        return (string) ($created[0]['id'] ?? throw new CrmException('CiviCRM did not return an activity ID.'));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<array<string, mixed>>
     */
    private function call(string $entity, string $action, array $params): array
    {
        $response = $this->http()->asForm()->post(
            rtrim((string) $this->organization->crm_url, '/')."/civicrm/ajax/api4/{$entity}/{$action}",
            ['params' => json_encode(['checkPermissions' => true, ...$params])],
        );

        $json = $response->json();

        if ($response->failed() || ! is_array($json) || ! empty($json['error_code']) || isset($json['error_message'])) {
            throw new CrmException("CiviCRM {$entity}.{$action} failed: ".($json['error_message'] ?? "HTTP {$response->status()}"));
        }

        return $json['values'] ?? [];
    }

    /**
     * APIv3 through the REST endpoint, for actions APIv4 lacks (completetransaction).
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callV3(string $entity, string $action, array $params): array
    {
        $response = $this->http()->asForm()->post(
            rtrim((string) $this->organization->crm_url, '/').'/civicrm/ajax/rest',
            ['entity' => $entity, 'action' => $action, 'json' => json_encode($params)],
        );

        $json = $response->json();

        if ($response->failed() || ! is_array($json) || ! empty($json['is_error'])) {
            throw new CrmException("CiviCRM {$entity}.{$action} failed: ".($json['error_message'] ?? "HTTP {$response->status()}"));
        }

        return $json;
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders([
            'X-Civi-Auth' => 'Bearer '.$this->organization->crm_api_key,
            'X-Requested-With' => 'XMLHttpRequest',
        ])->acceptJson()->timeout(20)->retry(2, 500, throw: false);
    }
}
