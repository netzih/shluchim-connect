<?php

namespace Tests\Feature;

use App\Crm\ContactMatcher;
use App\Jobs\SyncMessageToCrm;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CrmSyncTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create([
            'crm_driver' => 'civicrm',
            'crm_url' => 'https://crm.example.org',
            'crm_api_key' => 'secret-key',
            'crm_source_contact_id' => '1',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $phones
     */
    private function fakeCivi(array $phones): void
    {
        Http::fake([
            'crm.example.org/civicrm/ajax/api4/Phone/get' => Http::response(['values' => $phones]),
            'crm.example.org/civicrm/ajax/api4/Activity/create' => Http::response(['values' => [['id' => 555]]]),
            'crm.example.org/civicrm/ajax/api4/Activity/update' => Http::response(['values' => [['id' => 555]]]),
            'crm.example.org/civicrm/ajax/api4/Contact/update' => Http::response(['values' => [['id' => 42]]]),
        ]);
    }

    private function inboundMessage(string $body = 'Shalom'): Message
    {
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105553121']);

        return Message::factory()->for($conversation)->create(['organization_id' => $this->organization->id, 'body' => $body]);
    }

    private function replyTo(Message $message, string $body, mixed $at): Message
    {
        return Message::factory()->outbound()->for($message->conversation)->create(['body' => $body, 'created_at' => $at]);
    }

    /**
     * @return array<string, mixed>
     */
    private function sentValues(string $action): array
    {
        $request = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), "Activity/{$action}"))->last()[0];

        return json_decode($request['params'], true)['values'];
    }

    private function runSync(Message $message): void
    {
        (new SyncMessageToCrm($message))->handle(app(ContactMatcher::class));
    }

    public function test_a_unique_match_logs_the_text_as_an_activity(): void
    {
        $this->fakeCivi([['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('555', $message->fresh()->crm_activity_id);
        $conversation = $message->conversation->fresh();
        $this->assertSame('matched', $conversation->crm_match_status);
        $this->assertSame('Moshe Cohen', $conversation->contact_name);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), 'Activity/create')) {
                return false;
            }
            $values = json_decode($request['params'], true)['values'];

            return $request->hasHeader('X-Civi-Auth', 'Bearer secret-key')
                && $values['activity_type_id:name'] === 'Inbound SMS'
                && $values['source_contact_id'] === 42
                && $values['target_contact_id'] === [1];
        });
    }

    public function test_texts_within_four_hours_share_one_activity_with_the_full_transcript(): void
    {
        $this->travelTo(now()->setTime(18, 0));
        $this->fakeCivi([['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]);
        $question = $this->inboundMessage('Is there a minyan tonight?');
        $question->conversation->update(['contact_name' => 'Moshe Cohen']);
        $this->runSync($question);

        $answer = $this->replyTo($question, 'Yes, 7:30 pm', now()->addHours(3));
        $this->runSync($answer);

        Http::assertSentCount(3); // one lookup, one create, then the second text updates the same activity
        $values = $this->sentValues('update');
        $this->assertSame('Text conversation with Moshe Cohen (2 messages)', $values['subject']);
        $this->assertStringContainsString('Is there a minyan tonight?', $values['details']);
        $this->assertStringContainsString('Yes, 7:30 pm', $values['details']);
        $this->assertSame('555', $answer->fresh()->crm_activity_id);
    }

    public function test_a_gap_over_four_hours_starts_a_new_activity(): void
    {
        $this->fakeCivi([['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]);
        $first = $this->inboundMessage('Shalom');
        $this->runSync($first);

        $later = $this->replyTo($first, 'Good Shabbos', now()->addHours(5));
        $this->runSync($later);

        $creates = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), 'Activity/create'));
        $this->assertCount(2, $creates);
        $this->assertStringNotContainsString('Shalom', $this->sentValues('create')['details']);
    }

    public function test_a_deleted_activity_is_recreated(): void
    {
        $first = $this->inboundMessage();
        $first->update(['crm_activity_id' => '999']);
        $first->conversation->update(['crm_match_status' => 'matched', 'crm_contact_id' => '42', 'crm_matched_at' => now()]);
        Http::fake(['*Activity/update' => Http::response(['values' => []]), '*Activity/create' => Http::response(['values' => [['id' => 556]]])]);

        $reply = $this->replyTo($first, 'Thanks', now()->addMinute());
        $this->runSync($reply);

        $this->assertSame('556', $reply->fresh()->crm_activity_id);
        $this->assertSame('556', $first->fresh()->crm_activity_id);
    }

    public function test_lookup_matches_ten_and_eleven_digit_forms(): void
    {
        $this->fakeCivi([]);
        $this->runSync($this->inboundMessage());

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'Phone/get')
            && json_decode($request['params'], true)['where'][0] === ['phone_numeric', 'IN', ['15105553121', '5105553121']]);
    }

    public function test_a_shared_number_is_flagged_instead_of_guessing(): void
    {
        $this->fakeCivi([
            ['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen'],
            ['contact_id' => 43, 'contact_id.display_name' => 'Rivka Cohen'],
        ]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertNull($message->fresh()->crm_activity_id);
        $this->assertSame('ambiguous', $message->conversation->fresh()->crm_match_status);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'Activity/create'));
    }

    public function test_one_person_sharing_a_number_with_an_organization_is_matched(): void
    {
        $this->fakeCivi([
            ['contact_id' => 42, 'contact_id.display_name' => 'Rabbi Cohen', 'contact_id.contact_type' => 'Individual'],
            ['contact_id' => 1, 'contact_id.display_name' => 'Chabad Center', 'contact_id.contact_type' => 'Organization'],
            ['contact_id' => 7, 'contact_id.display_name' => 'Cohen Household', 'contact_id.contact_type' => 'Household'],
        ]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $conversation = $message->conversation->fresh();
        $this->assertSame('matched', $conversation->crm_match_status);
        $this->assertSame('42', $conversation->crm_contact_id);
        $this->assertSame('555', $message->fresh()->crm_activity_id);
    }

    public function test_two_people_sharing_a_number_stay_ambiguous(): void
    {
        $this->fakeCivi([
            ['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual'],
            ['contact_id' => 43, 'contact_id.display_name' => 'Rivka Cohen', 'contact_id.contact_type' => 'Individual'],
            ['contact_id' => 7, 'contact_id.display_name' => 'Cohen Household', 'contact_id.contact_type' => 'Household'],
        ]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('ambiguous', $message->conversation->fresh()->crm_match_status);
    }

    public function test_unknown_numbers_are_left_unmatched(): void
    {
        $this->fakeCivi([]);
        $message = $this->inboundMessage();

        $this->runSync($message);

        $this->assertSame('unmatched', $message->conversation->fresh()->crm_match_status);
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'Activity/create'));
    }

    public function test_a_recent_match_is_trusted_without_asking_the_crm(): void
    {
        $this->fakeCivi([]);
        $message = $this->inboundMessage();
        $message->conversation->update(['crm_match_status' => 'matched', 'crm_contact_id' => '42', 'crm_matched_at' => now()->subMinutes(5)]);

        $this->runSync($message);

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'Phone/get'));
        $this->assertSame('555', $message->fresh()->crm_activity_id);
    }

    public function test_a_contact_merged_into_another_is_followed_to_the_record_that_has_the_number_now(): void
    {
        $this->fakeCivi([['contact_id' => 77, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual']]);
        $message = $this->inboundMessage();
        $message->conversation->update(['crm_match_status' => 'matched', 'crm_contact_id' => '2569', 'contact_name' => null, 'crm_matched_at' => now()->subMinutes(30)]);

        $this->runSync($message);

        $conversation = $message->conversation->fresh();
        $this->assertSame('matched', $conversation->crm_match_status);
        $this->assertSame('77', $conversation->crm_contact_id);
        $this->assertSame('Moshe Cohen', $conversation->contact_name);
        $this->assertSame(77, $this->sentValues('create')['source_contact_id']);
    }

    public function test_a_contact_picked_from_several_sharing_the_number_stays_picked(): void
    {
        $this->fakeCivi([
            ['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual'],
            ['contact_id' => 43, 'contact_id.display_name' => 'Rivka Cohen', 'contact_id.contact_type' => 'Individual'],
        ]);
        $message = $this->inboundMessage();
        $message->conversation->update(['crm_match_status' => 'matched', 'crm_contact_id' => '43', 'contact_name' => 'Rivka Cohen', 'crm_matched_at' => now()->subDay()]);

        $this->runSync($message);

        $conversation = $message->conversation->fresh();
        $this->assertSame('matched', $conversation->crm_match_status);
        $this->assertSame('43', $conversation->crm_contact_id);
        $this->assertTrue($conversation->crm_matched_at->greaterThan(now()->subMinute()));
        $this->assertSame(43, $this->sentValues('create')['source_contact_id']);
    }

    public function test_a_contact_known_only_by_their_number_keeps_the_caller_id_name(): void
    {
        $this->fakeCivi([['contact_id' => 88, 'contact_id.display_name' => '(510) 555-3121', 'contact_id.contact_type' => 'Individual']]);
        $message = $this->inboundMessage();
        $message->conversation->update(['contact_name' => 'COHEN MOSHE']);

        $this->runSync($message);

        $conversation = $message->conversation->fresh();
        $this->assertSame('88', $conversation->crm_contact_id);
        $this->assertSame('COHEN MOSHE', $conversation->contact_name);
    }

    public function test_an_already_logged_message_is_not_logged_again(): void
    {
        $this->fakeCivi([['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]);
        $message = $this->inboundMessage();

        $this->runSync($message);
        $this->runSync($message);

        Http::assertSentCount(2); // one lookup, one activity
    }

    public function test_stop_marks_the_contact_do_not_text(): void
    {
        $this->fakeCivi([['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]);
        $message = $this->inboundMessage('STOP');
        $message->conversation->update(['opted_out_at' => now()]);

        $this->runSync($message);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'Contact/update')
            && json_decode($request['params'], true)['values'] === ['do_not_sms' => true]);
    }

    public function test_nothing_happens_without_a_crm(): void
    {
        Http::fake();
        $this->organization->update(['crm_driver' => null]);

        $this->runSync($this->inboundMessage());

        Http::assertNothingSent();
    }
}
