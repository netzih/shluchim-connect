<?php

namespace Tests\Feature;

use App\Crm\ContactMatcher;
use App\Crm\CrmException;
use App\Crm\CrmManager;
use App\Crm\SalesforceConnector;
use App\Jobs\SyncCallToCrm;
use App\Jobs\SyncMessageToCrm;
use App\Jobs\SyncVoicemailToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\Voicemail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SalesforceCrmTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://acme.my.salesforce.com/services/data/'.SalesforceConnector::API_VERSION;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create([
            'crm_driver' => 'salesforce',
            'crm_url' => 'https://acme.my.salesforce.com',
            'crm_client_id' => 'consumer-key',
            'crm_api_key' => 'consumer-secret',
            'crm_do_not_text_field' => 'Do_Not_Text__c',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $records  search results, as [type, id, name]
     * @param  array<string, mixed>  $more  extra URL fakes, checked first
     */
    private function fakeSalesforce(array $records, array $more = []): void
    {
        Http::fake([
            ...$more,
            'acme.my.salesforce.com/services/oauth2/token' => Http::response(['access_token' => 'token-1', 'instance_url' => 'https://acme.my.salesforce.com']),
            'acme.my.salesforce.com/services/data/*/search*' => Http::response(['searchRecords' => array_map(
                fn (array $r): array => ['attributes' => ['type' => $r[0]], 'Id' => $r[1], 'Name' => $r[2]],
                $records,
            )]),
            'acme.my.salesforce.com/services/data/*/sobjects/Task' => Http::response(['id' => '00T000000000001AAA', 'success' => true], 201),
            'acme.my.salesforce.com/services/data/*/sobjects/*/*' => Http::response(null, 204),
        ]);
    }

    private function inboundMessage(string $body = 'Shalom'): Message
    {
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105553121']);

        return Message::factory()->for($conversation)->create(['organization_id' => $this->organization->id, 'body' => $body]);
    }

    private function runSync(Message $message): void
    {
        (new SyncMessageToCrm($message))->handle(app(ContactMatcher::class));
    }

    /**
     * @return array<string, mixed>
     */
    private function lastTaskCreated(): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::API.'/sobjects/Task')->last()[0]->data();
    }

    public function test_it_signs_in_with_client_credentials_and_logs_a_text_as_a_completed_task(): void
    {
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('00T000000000001AAA', $message->fresh()->crm_activity_id);
        $conversation = $message->conversation->fresh();
        $this->assertSame('matched', $conversation->crm_match_status);
        $this->assertSame('003000000000042AAA', $conversation->crm_contact_id);
        $this->assertSame('Moshe Cohen', $conversation->contact_name);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acme.my.salesforce.com/services/oauth2/token'
            && $request['grant_type'] === 'client_credentials'
            && $request['client_id'] === 'consumer-key'
            && $request['client_secret'] === 'consumer-secret');

        $task = $this->lastTaskCreated();
        $this->assertSame('003000000000042AAA', $task['WhoId']);
        $this->assertSame('Completed', $task['Status']);
        $this->assertSame('Text conversation with Moshe Cohen (1 message)', $task['Subject']);
        $this->assertStringContainsString("Moshe Cohen\nShalom", $task['Description']);
        $this->assertSame($message->created_at->setTimezone('America/Los_Angeles')->toDateString(), $task['ActivityDate']);
        $this->assertArrayNotHasKey('OwnerId', $task);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/sobjects/Task' && $request->hasHeader('Authorization', 'Bearer token-1'));
    }

    public function test_lookup_searches_phone_fields_for_ten_and_eleven_digit_forms(): void
    {
        $this->fakeSalesforce([]);

        $this->runSync($this->inboundMessage());

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), self::API.'/search')
            && $request['q'] === 'FIND {5105553121 OR 15105553121} IN PHONE FIELDS RETURNING Contact(Id, Name), Lead(Id, Name WHERE IsConverted = false) LIMIT 25');
        $this->assertSame('unmatched', Conversation::first()->crm_match_status);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/sobjects/Task'));
    }

    public function test_a_contact_wins_over_a_lead_with_the_same_number(): void
    {
        $this->fakeSalesforce([['Lead', '00Q000000000007AAA', 'Moshe Cohen (lead)'], ['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('003000000000042AAA', $message->conversation->fresh()->crm_contact_id);
    }

    public function test_an_unconverted_lead_is_matched_when_no_contact_has_the_number(): void
    {
        $this->fakeSalesforce([['Lead', '00Q000000000007AAA', 'New Person']]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('00Q000000000007AAA', $message->conversation->fresh()->crm_contact_id);
        $this->assertSame('00Q000000000007AAA', $this->lastTaskCreated()['WhoId']);
    }

    public function test_two_contacts_sharing_a_number_stay_ambiguous(): void
    {
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen'], ['Contact', '003000000000043AAA', 'Rivka Cohen']]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('ambiguous', $message->conversation->fresh()->crm_match_status);
        $this->assertNull($message->fresh()->crm_activity_id);
    }

    public function test_later_texts_in_the_session_rewrite_the_same_task(): void
    {
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $question = $this->inboundMessage('Is there a minyan tonight?');
        $this->runSync($question);

        $answer = Message::factory()->outbound()->for($question->conversation)->create(['body' => 'Yes, 7:30 pm', 'created_at' => now()->addHour()]);
        $this->runSync($answer);

        $patch = Http::recorded(fn (Request $request): bool => $request->method() === 'PATCH')->last()[0];
        $this->assertSame(self::API.'/sobjects/Task/00T000000000001AAA', $patch->url());
        $this->assertSame('Text conversation with Moshe Cohen (2 messages)', $patch['Subject']);
        $this->assertStringContainsString('Is there a minyan tonight?', $patch['Description']);
        $this->assertStringContainsString('Yes, 7:30 pm', $patch['Description']);
        $this->assertStringNotContainsString('<', $patch['Description']);
        $this->assertSame('00T000000000001AAA', $answer->fresh()->crm_activity_id);
    }

    public function test_a_task_deleted_in_salesforce_is_recreated(): void
    {
        $first = $this->inboundMessage();
        $first->update(['crm_activity_id' => '00T000000000999AAA']);
        $first->conversation->update(['crm_match_status' => 'matched', 'crm_contact_id' => '003000000000042AAA', 'crm_matched_at' => now()]);
        $this->fakeSalesforce([], [
            'acme.my.salesforce.com/services/data/*/sobjects/Task/00T000000000999AAA' => Http::response([['errorCode' => 'ENTITY_IS_DELETED', 'message' => 'entity is deleted']], 404),
        ]);

        $reply = Message::factory()->outbound()->for($first->conversation)->create(['body' => 'Thanks', 'created_at' => now()->addMinute()]);
        $this->runSync($reply);

        $this->assertSame('00T000000000001AAA', $reply->fresh()->crm_activity_id);
        $this->assertSame('00T000000000001AAA', $first->fresh()->crm_activity_id);
    }

    public function test_stop_ticks_the_do_not_text_field_on_the_contact(): void
    {
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $message = $this->inboundMessage('STOP');
        $message->conversation->update(['opted_out_at' => now()]);

        $this->runSync($message);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH'
            && $request->url() === self::API.'/sobjects/Contact/003000000000042AAA'
            && $request->data() === ['Do_Not_Text__c' => true]);
    }

    public function test_stop_from_a_lead_updates_the_lead(): void
    {
        $this->fakeSalesforce([['Lead', '00Q000000000007AAA', 'New Person']]);
        $message = $this->inboundMessage('STOP');
        $message->conversation->update(['opted_out_at' => now()]);

        $this->runSync($message);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && $request->url() === self::API.'/sobjects/Lead/00Q000000000007AAA');
    }

    public function test_stop_without_a_do_not_text_field_only_logs_the_text(): void
    {
        $this->organization->update(['crm_do_not_text_field' => null]);
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $message = $this->inboundMessage('STOP');
        $message->conversation->update(['opted_out_at' => now()]);

        $this->runSync($message);

        $this->assertNotNull($message->fresh()->crm_activity_id);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'PATCH');
    }

    public function test_a_voicemail_is_logged_as_an_inbound_call_task(): void
    {
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105553121']);
        $voicemail = Voicemail::create([
            'organization_id' => $this->organization->id, 'conversation_id' => $conversation->id,
            'recording_sid' => 'RE1', 'recording_url' => 'https://api.twilio.com/RE1', 'duration' => 75, 'from' => '+15105553121',
        ]);

        (new SyncVoicemailToCrm($voicemail))->handle(app(ContactMatcher::class));

        $this->assertSame('00T000000000001AAA', $voicemail->fresh()->crm_activity_id);
        $task = $this->lastTaskCreated();
        $this->assertSame('Voicemail (01:15)', $task['Subject']);
        $this->assertSame('Call', $task['TaskSubtype']);
        $this->assertSame('Inbound', $task['CallType']);
        $this->assertSame(75, $task['CallDurationInSeconds']);
        $this->assertStringNotContainsString('Transcript', $task['Description']);
    }

    public function test_a_transcribed_voicemail_includes_its_words_in_the_task(): void
    {
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105553121']);
        $voicemail = Voicemail::create([
            'organization_id' => $this->organization->id, 'conversation_id' => $conversation->id,
            'recording_sid' => 'RE1', 'recording_url' => 'https://api.twilio.com/RE1', 'duration' => 12, 'from' => '+15105553121',
            'transcript' => 'Can I bring my son to the Shabbos dinner?',
        ]);

        (new SyncVoicemailToCrm($voicemail))->handle(app(ContactMatcher::class));

        $this->assertStringContainsString('Transcript: “Can I bring my son to the Shabbos dinner?”', $this->lastTaskCreated()['Description']);
    }

    public function test_an_outgoing_call_is_logged_as_an_outbound_call_task_assigned_to_the_chosen_user(): void
    {
        $this->organization->update(['crm_source_contact_id' => '005000000000001AAA']);
        $this->fakeSalesforce([['Contact', '003000000000042AAA', 'Moshe Cohen']]);
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105553121', 'contact_name' => 'Moshe Cohen']);
        $call = Call::create([
            'organization_id' => $this->organization->id, 'conversation_id' => $conversation->id, 'call_sid' => 'CA9',
            'direction' => 'outbound', 'to' => '+15105553121', 'outcome' => 'connected', 'duration' => 192,
        ]);

        (new SyncCallToCrm($call))->handle(app(ContactMatcher::class));

        $task = $this->lastTaskCreated();
        $this->assertSame('Outgoing call to Moshe Cohen (03:12)', $task['Subject']);
        $this->assertSame('Outbound', $task['CallType']);
        $this->assertSame(192, $task['CallDurationInSeconds']);
        $this->assertSame('005000000000001AAA', $task['OwnerId']);
    }

    public function test_the_session_is_reused_and_renewed_when_salesforce_expires_it(): void
    {
        $tokens = 0;
        $searches = 0;
        Http::fake([
            'acme.my.salesforce.com/services/oauth2/token' => function () use (&$tokens) {
                $tokens++;

                return Http::response(['access_token' => "token-{$tokens}", 'instance_url' => 'https://acme.my.salesforce.com']);
            },
            'acme.my.salesforce.com/services/data/*/search*' => function (Request $request) use (&$searches) {
                $searches++;

                return $request->hasHeader('Authorization', 'Bearer token-1') && $searches > 1
                    ? Http::response([['errorCode' => 'INVALID_SESSION_ID', 'message' => 'Session expired or invalid']], 401)
                    : Http::response(['searchRecords' => []]);
            },
        ]);
        $crm = CrmManager::for($this->organization);

        $crm->findContactsByPhone('+15105553121');
        CrmManager::for($this->organization->fresh())->findContactsByPhone('+15105553121');

        $this->assertSame(2, $tokens); // signed in once, reused from the cache, then signed in again after the 401
        $this->assertSame(3, $searches);
    }

    public function test_a_bad_secret_reports_salesforces_reason(): void
    {
        Http::fake(['*/services/oauth2/token' => Http::response(['error' => 'invalid_client', 'error_description' => 'invalid client credentials'], 400)]);

        $this->expectException(CrmException::class);
        $this->expectExceptionMessage('Salesforce sign-in failed: invalid client credentials');

        CrmManager::for($this->organization)->testConnection();
    }

    public function test_the_connection_test_checks_the_do_not_text_field_exists(): void
    {
        $this->fakeSalesforce([], [
            'acme.my.salesforce.com/services/data/*/query*' => Http::response(['records' => [['Name' => 'Chabad of Acme']]]),
            'acme.my.salesforce.com/services/data/*/sobjects/Contact/describe' => Http::response(['fields' => [['name' => 'DoNotCall', 'type' => 'boolean']]]),
        ]);

        $this->expectExceptionMessage('Connected to Chabad of Acme, but Contact has no checkbox field named Do_Not_Text__c.');

        CrmManager::for($this->organization)->testConnection();
    }

    public function test_the_connection_test_returns_the_org_name(): void
    {
        $this->fakeSalesforce([], [
            'acme.my.salesforce.com/services/data/*/query*' => Http::response(['records' => [['Name' => 'Chabad of Acme']]]),
            'acme.my.salesforce.com/services/data/*/sobjects/Contact/describe' => Http::response(['fields' => [['name' => 'do_not_text__c', 'type' => 'boolean']]]),
        ]);

        $this->assertSame('Chabad of Acme', CrmManager::for($this->organization)->testConnection());
    }

    public function test_a_lightning_address_is_turned_into_the_my_domain_address(): void
    {
        $this->organization->update(['crm_url' => 'https://acme--dev.sandbox.lightning.force.com/lightning/page/home']);
        Http::fake(['*' => Http::response(['access_token' => 't', 'instance_url' => 'https://acme--dev.sandbox.my.salesforce.com', 'searchRecords' => []])]);
        $crm = CrmManager::for($this->organization);

        $crm->findContactsByPhone('+15105553121');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://acme--dev.sandbox.my.salesforce.com/services/oauth2/token');
        $this->assertSame('https://acme--dev.sandbox.my.salesforce.com/003000000000042AAA', $crm->contactUrl('003000000000042AAA'));
    }

    public function test_salesforce_is_off_until_the_consumer_key_is_filled_in(): void
    {
        $this->organization->update(['crm_client_id' => null]);

        $this->assertNull(CrmManager::for($this->organization));
    }

    public function test_switching_crms_keeps_each_login_and_matches_numbers_again(): void
    {
        $conversation = Conversation::factory()->for($this->organization)->create([
            'phone' => '+15105553121', 'crm_match_status' => 'matched', 'crm_contact_id' => '003000000000042AAA', 'crm_matched_at' => now(),
        ]);

        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'civi-key', 'crm_source_contact_id' => '1']);

        $organization = $this->organization->fresh();
        $this->assertSame('civi-key', $organization->crm_api_key);
        $this->assertNull($organization->crm_client_id);
        $this->assertNull($organization->crm_do_not_text_field);
        $this->assertNull($conversation->fresh()->crm_contact_id);

        $organization->update(['crm_driver' => 'salesforce']);

        $organization = $organization->fresh();
        $this->assertSame('https://acme.my.salesforce.com', $organization->crm_url);
        $this->assertSame('consumer-key', $organization->crm_client_id);
        $this->assertSame('consumer-secret', $organization->crm_api_key);
        $this->assertSame('Do_Not_Text__c', $organization->crm_do_not_text_field);
        $this->assertNull($organization->crm_source_contact_id);
        $this->assertSame(['crm_url' => 'https://crm.example.org', 'crm_api_key' => 'civi-key', 'crm_source_contact_id' => '1'], $organization->crmSettingsFor('civicrm'));

        $organization->update(['crm_driver' => 'civicrm']);

        $organization = $organization->fresh();
        $this->assertSame('https://crm.example.org', $organization->crm_url);
        $this->assertSame('civi-key', $organization->crm_api_key);
        $this->assertSame('1', $organization->crm_source_contact_id);
        $this->assertNull($organization->crm_client_id);
    }

    public function test_choosing_no_crm_disconnects_but_keeps_the_login(): void
    {
        $this->organization->update(['crm_driver' => null]);

        $this->assertNull(CrmManager::for($this->organization->fresh()));
        $this->assertNull($this->organization->fresh()->crm_api_key);

        $this->organization->update(['crm_driver' => 'salesforce']);

        $this->assertInstanceOf(SalesforceConnector::class, CrmManager::for($this->organization->fresh()));
    }

    public function test_a_saved_login_can_be_removed(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'civi-key']);

        $this->organization->fresh()->forgetCrm('salesforce');

        $organization = $this->organization->fresh();
        $this->assertSame([], $organization->crmSettingsFor('salesforce'));
        $this->assertSame('civi-key', $organization->crm_api_key);

        $organization->forgetCrm('civicrm');

        $organization = $organization->fresh();
        $this->assertNull($organization->crm_driver);
        $this->assertNull($organization->crm_saved);
        $this->assertSame([], $organization->crmSettingsFor('civicrm'));
    }

    public function test_a_new_contact_gets_the_mobile_number_email_and_chosen_owner(): void
    {
        $this->organization->update(['crm_source_contact_id' => '005000000000001AAA']);
        Http::fake([
            'acme.my.salesforce.com/services/oauth2/token' => Http::response(['access_token' => 'token-1', 'instance_url' => 'https://acme.my.salesforce.com']),
            'acme.my.salesforce.com/services/data/*/sobjects/Contact' => Http::response(['id' => '003000000000088AAA', 'success' => true], 201),
        ]);

        $contact = CrmManager::for($this->organization)->createContact('+15105553121', 'Moshe', 'Cohen', 'moshe@example.com');

        $this->assertSame('003000000000088AAA', $contact->id);
        $this->assertSame('Moshe Cohen', $contact->name);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::API.'/sobjects/Contact'
            && $request->data() === ['FirstName' => 'Moshe', 'LastName' => 'Cohen', 'MobilePhone' => '(510) 555-3121', 'Email' => 'moshe@example.com', 'OwnerId' => '005000000000001AAA']);
    }

    public function test_a_new_contact_without_an_email_leaves_it_out(): void
    {
        Http::fake([
            'acme.my.salesforce.com/services/oauth2/token' => Http::response(['access_token' => 'token-1', 'instance_url' => 'https://acme.my.salesforce.com']),
            'acme.my.salesforce.com/services/data/*/sobjects/Contact' => Http::response(['id' => '003000000000088AAA', 'success' => true], 201),
        ]);

        CrmManager::for($this->organization)->createContact('+15105553121', 'Moshe', 'Cohen');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/sobjects/Contact'
            && $request->data() === ['FirstName' => 'Moshe', 'LastName' => 'Cohen', 'MobilePhone' => '(510) 555-3121']);
    }

    public function test_a_caller_known_only_by_their_number_gets_it_as_their_last_name(): void
    {
        Http::fake([
            'acme.my.salesforce.com/services/oauth2/token' => Http::response(['access_token' => 'token-1', 'instance_url' => 'https://acme.my.salesforce.com']),
            'acme.my.salesforce.com/services/data/*/sobjects/Contact' => Http::response(['id' => '003000000000088AAA', 'success' => true], 201),
        ]);

        CrmManager::for($this->organization)->createContact('+15105553121', '', '');
        CrmManager::for($this->organization)->createContact('+15105553121', 'Moshe', '');

        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/sobjects/Contact'
            && $request->data() === ['LastName' => '(510) 555-3121', 'MobilePhone' => '(510) 555-3121']);
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/sobjects/Contact'
            && $request->data() === ['LastName' => 'Moshe', 'MobilePhone' => '(510) 555-3121']);
    }

    public function test_a_duplicate_rule_block_is_reported_in_salesforces_words(): void
    {
        Http::fake([
            'acme.my.salesforce.com/services/oauth2/token' => Http::response(['access_token' => 'token-1', 'instance_url' => 'https://acme.my.salesforce.com']),
            'acme.my.salesforce.com/services/data/*/sobjects/Contact' => Http::response([['errorCode' => 'DUPLICATES_DETECTED', 'message' => 'Use one of these records?']], 400),
        ]);

        $this->expectExceptionMessage('Salesforce Contact create failed: Use one of these records?');

        CrmManager::for($this->organization)->createContact('+15105553121', 'Moshe', 'Cohen');
    }
}
