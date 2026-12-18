<?php

namespace App\Crm;

use App\Models\Call;
use App\Models\Donation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\Voicemail;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Salesforce through its REST API. Each organization connects its own Salesforce org with an
 * External Client App (or Connected App) that has the OAuth client credentials flow turned on,
 * so the app signs in as that app's run-as user without anyone clicking through a login.
 *
 * People are Contacts, falling back to unconverted Leads. Activities are completed Tasks.
 */
class SalesforceConnector implements CrmConnector
{
    public const API_VERSION = 'v62.0';

    /**
     * Task.Description holds at most 32,000 characters.
     */
    private const DESCRIPTION_LIMIT = 32000;

    public function __construct(private Organization $organization) {}

    public function testConnection(): string
    {
        $name = $this->query('SELECT Name FROM Organization LIMIT 1')[0]['Name'] ?? 'Salesforce';

        if ($field = $this->doNotTextField()) {
            $response = $this->request('GET', '/sobjects/Contact/describe');
            $response->successful() || $this->fail('Contact describe', $response);

            $checkbox = collect($response->json('fields'))->first(fn (array $f): bool => strcasecmp($f['name'], $field) === 0 && $f['type'] === 'boolean');

            if (! $checkbox) {
                throw new CrmException("Connected to {$name}, but Contact has no checkbox field named {$field}.");
            }
        }

        return $name;
    }

    public function findContactsByPhone(string $e164): array
    {
        $digits = preg_replace('/\D/', '', $e164);
        $terms = array_values(array_unique(array_filter([
            str_starts_with($digits, '1') && strlen($digits) === 11 ? substr($digits, 1) : null,
            $digits,
        ])));

        if ($terms === []) {
            return [];
        }

        // SOSL phone search ignores formatting, so "(510) 555-3121" matches 5105553121.
        $response = $this->request('GET', '/search', ['q' => 'FIND {'.implode(' OR ', $terms).'} IN PHONE FIELDS '
            .'RETURNING Contact(Id, Name), Lead(Id, Name WHERE IsConverted = false) LIMIT 25']);
        $response->successful() || $this->fail('phone search', $response);

        $found = collect($response->json('searchRecords') ?? []);
        $contacts = $found->where('attributes.type', 'Contact');

        // A Contact is the person; a Lead with the same number is usually the record they came from.
        return ($contacts->isNotEmpty() ? $contacts : $found)
            ->map(fn (array $record): CrmContact => new CrmContact((string) $record['Id'], (string) ($record['Name'] ?? '')))
            ->unique('id')
            ->values()
            ->all();
    }

    public function createContact(string $e164, string $firstName, string $lastName, ?string $email = null): CrmContact
    {
        $values = array_filter([
            'FirstName' => $lastName !== '' ? $firstName : '',
            // Salesforce requires a last name; a caller known only by their number gets it as their name.
            'LastName' => $lastName !== '' ? $lastName : ($firstName !== '' ? $firstName : PhoneNumber::display($e164)),
            'MobilePhone' => PhoneNumber::display($e164),
            'Email' => $email,
            'OwnerId' => $this->organization->crm_source_contact_id ?: null,
        ]);

        $response = $this->request('POST', '/sobjects/Contact', $values);
        $response->successful() || $this->fail('Contact create', $response);

        $id = $response->json('id') ?? throw new CrmException('Salesforce did not return a contact ID.');

        return new CrmContact((string) $id, trim("{$firstName} {$lastName}"));
    }

    public function logTextSession(array $messages, string $contactId, ?string $activityId = null): string
    {
        $first = $messages[0];
        $conversation = $first->conversation;
        $name = $conversation->contact_name ?: PhoneNumber::display($conversation->phone);
        $count = count($messages);
        $subject = Str::limit("Text conversation with {$name} ({$count} ".Str::plural('message', $count).')', 250);
        $description = $this->transcript($messages, $name);

        if ($activityId) {
            $response = $this->request('PATCH', '/sobjects/Task/'.rawurlencode($activityId), ['Subject' => $subject, 'Description' => $description]);

            if ($response->successful()) {
                return $activityId;
            }

            // A 404 means the task was deleted in Salesforce; start a new one.
            $response->status() === 404 || $this->fail('Task update', $response);
        }

        return $this->createTask($contactId, $first->created_at, [
            'Subject' => $subject,
            'Description' => $description,
        ]);
    }

    /**
     * @param  list<Message>  $messages
     */
    private function transcript(array $messages, string $contactName): string
    {
        $timezone = $this->organization->timezone;
        $firstDay = $messages[0]->created_at->copy()->setTimezone($timezone)->toDateString();

        $text = collect($messages)->map(function (Message $message) use ($timezone, $firstDay, $contactName): string {
            $at = $message->created_at->copy()->setTimezone($timezone);
            $time = $at->toDateString() === $firstDay ? $at->format('g:i a') : $at->format('D M j, g:i a');
            $sender = $message->isInbound() ? $contactName : ($message->sentBy?->name ?? $this->organization->name);

            $body = (string) $message->body;
            if ($message->media) {
                $body .= ($body === '' ? '' : "\n").'['.count($message->media).' '.Str::plural('attachment', count($message->media)).']';
            }
            if (in_array($message->status, ['failed', 'undelivered'], true)) {
                $body .= ' (not delivered)';
            }

            return "{$time} · {$sender}\n{$body}";
        })->implode("\n\n");

        return Str::limit($text, self::DESCRIPTION_LIMIT - 100, "\n\n… (shortened; the full conversation is in Shluchim Connect)");
    }

    public function logVoicemail(Voicemail $voicemail, string $contactId): string
    {
        $who = $voicemail->mailboxName() ? " for {$voicemail->mailboxName()}" : '';

        return $this->createTask($contactId, $voicemail->created_at, [
            'Subject' => Str::limit("Voicemail{$who} (".gmdate('i:s', (int) $voicemail->duration).')', 250),
            'Description' => "Voicemail left on {$this->organization->name}'s line{$who}. Listen in Shluchim Connect."
                .($voicemail->transcript ? "\n\nTranscript: “{$voicemail->transcript}”" : ''),
            'TaskSubtype' => 'Call',
            'CallType' => 'Inbound',
            'CallDurationInSeconds' => (int) $voicemail->duration,
        ]);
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

        return $this->createTask($contactId, $call->created_at, [
            'Subject' => Str::limit("Outgoing call to {$name} ({$result})", 250),
            'Description' => "Called from {$this->organization->name}'s number{$by}.",
            'TaskSubtype' => 'Call',
            'CallType' => 'Outbound',
            'CallDurationInSeconds' => $call->outcome === 'connected' ? (int) $call->duration : 0,
        ]);
    }

    public function markDoNotText(string $contactId): void
    {
        $field = $this->doNotTextField();

        if (! $field) {
            return; // Salesforce has no standard do-not-text field, and this organization has not named one.
        }

        $object = str_starts_with($contactId, '00Q') ? 'Lead' : 'Contact';
        $response = $this->request('PATCH', "/sobjects/{$object}/".rawurlencode($contactId), [$field => true]);
        $response->successful() || $this->fail("{$object} update", $response);
    }

    /**
     * Salesforce has no donor-facing receipt page.
     */
    public function receiptLink(string $crmDonationId): ?CrmReceiptLink
    {
        return null;
    }

    public function contactUrl(string $contactId): ?string
    {
        // Salesforce redirects /{record id} to the record's page, whatever the object.
        return $this->baseUrl().'/'.rawurlencode($contactId);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    /**
     * A completed Task, since Opportunities depend on how each org set up Salesforce (NPSP or not).
     * Salesforce can't send receipts, so $sendReceipt is ignored.
     */
    public function logDonation(Donation $donation, string $contactId, bool $sendReceipt): string
    {
        $card = $donation->cardForDisplay();

        return $this->createTask($contactId, $donation->created_at, [
            'Subject' => Str::limit("Donation {$donation->amountForDisplay()}", 250),
            'Description' => trim(implode("\n", array_filter([
                "Gave {$donation->amountForDisplay()} to {$this->organization->name} by ".strtolower(Donation::SOURCES[$donation->source] ?? $donation->source).'.',
                $card ? "Card: {$card}" : null,
                $donation->dedication ? "Dedication: {$donation->dedication}" : null,
                $donation->charge_id ? "Charge ID: {$donation->charge_id}" : null,
            ]))),
            'TaskSubtype' => 'Task',
        ]);
    }

    private function createTask(string $whoId, mixed $occurredAt, array $fields): string
    {
        $values = [
            'WhoId' => $whoId,
            'Status' => 'Completed',
            'ActivityDate' => $occurredAt?->copy()->setTimezone($this->organization->timezone)->toDateString(),
            ...$fields,
        ];

        if ($ownerId = $this->organization->crm_source_contact_id) {
            $values['OwnerId'] = $ownerId;
        }

        $response = $this->request('POST', '/sobjects/Task', $values);
        $response->successful() || $this->fail('Task create', $response);

        return (string) ($response->json('id') ?? throw new CrmException('Salesforce did not return a task ID.'));
    }

    private function doNotTextField(): ?string
    {
        return $this->organization->crm_do_not_text_field ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function query(string $soql): array
    {
        $response = $this->request('GET', '/query', ['q' => $soql]);
        $response->successful() || $this->fail('query', $response);

        return $response->json('records') ?? [];
    }

    /**
     * Calls the REST API, signing in again once if the cached session has expired.
     *
     * @param  array<string, mixed>  $data  query parameters for GET, a JSON body otherwise
     */
    private function request(string $method, string $path, array $data = [], bool $signedInAgain = false): Response
    {
        $session = $this->session(fresh: $signedInAgain);

        $response = Http::withToken($session['access_token'])
            ->acceptJson()
            ->timeout(20)
            ->retry(2, 500, fn (Throwable $exception): bool => $exception instanceof ConnectionException, throw: false)
            ->send($method, $session['instance_url'].'/services/data/'.self::API_VERSION.$path, $method === 'GET' ? ['query' => $data] : ['json' => $data]);

        if ($response->status() === 401 && ! $signedInAgain) {
            return $this->request($method, $path, $data, signedInAgain: true);
        }

        return $response;
    }

    /**
     * An access token from the client credentials flow, cached (encrypted) until Salesforce rejects it.
     *
     * @return array{access_token: string, instance_url: string}
     */
    private function session(bool $fresh = false): array
    {
        $key = 'salesforce-session:'.$this->organization->id.':'.hash_hmac('sha256', implode('|', [
            $this->baseUrl(), $this->organization->crm_client_id, $this->organization->crm_api_key,
        ]), (string) config('app.key'));

        if (! $fresh && ($cached = Cache::get($key))) {
            return json_decode(Crypt::decryptString($cached), true);
        }

        $response = Http::asForm()->acceptJson()->timeout(20)->post($this->baseUrl().'/services/oauth2/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $this->organization->crm_client_id,
            'client_secret' => $this->organization->crm_api_key,
        ]);

        if ($response->failed() || ! $response->json('access_token')) {
            throw new CrmException('Salesforce sign-in failed: '.($response->json('error_description') ?? $response->json('error') ?? "HTTP {$response->status()}"));
        }

        $session = [
            'access_token' => (string) $response->json('access_token'),
            'instance_url' => rtrim((string) ($response->json('instance_url') ?: $this->baseUrl()), '/'),
        ];

        Cache::put($key, Crypt::encryptString(json_encode($session)), now()->addHour());

        return $session;
    }

    /**
     * The org's My Domain address. A pasted Lightning address (….lightning.force.com) is turned
     * into the matching ….my.salesforce.com one, since only that domain issues tokens.
     */
    private function baseUrl(): string
    {
        $host = (string) parse_url((string) $this->organization->crm_url, PHP_URL_HOST);

        return 'https://'.preg_replace('/\.lightning\.force\.com$/i', '.my.salesforce.com', $host);
    }

    private function fail(string $what, Response $response): never
    {
        $error = $response->json('0.message') ?? $response->json('message') ?? "HTTP {$response->status()}";

        throw new CrmException("Salesforce {$what} failed: {$error}");
    }
}
