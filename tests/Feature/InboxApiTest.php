<?php

namespace Tests\Feature;

use App\Jobs\SyncMessageToCrm;
use App\Jobs\SyncVoicemailToCrm;
use App\Models\Conversation;
use App\Models\ConversationNote;
use App\Models\Donation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\RecurringGift;
use App\Models\SavedReply;
use App\Models\User;
use App\Models\Voicemail;
use App\Services\MessageSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;

class InboxApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $user;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->organization = Organization::factory()->create();
        $this->user = User::factory()->create();
        $this->organization->users()->attach($this->user, ['role' => 'staff']);
        $this->conversation = Conversation::factory()->for($this->organization)->create(['contact_name' => 'Moshe Cohen', 'unread_count' => 2]);
        Message::factory()->for($this->conversation)->create(['organization_id' => $this->organization->id, 'body' => 'Shalom']);
    }

    private function api(string $name, array $params = []): string
    {
        return route("api.v1.{$name}", ['organization' => $this->organization->slug, ...$params]);
    }

    public function test_requires_login(): void
    {
        $this->getJson($this->api('conversations.index'))->assertUnauthorized();
    }

    public function test_me_lists_the_users_organizations(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson(route('api.v1.me'))
            ->assertOk()
            ->assertJsonPath('organizations.0.slug', $this->organization->slug)
            ->assertJsonPath('organizations.0.unread', 2)
            ->assertJsonPath('organizations.0.can_reply', false);
    }

    public function test_me_says_what_callers_hear_right_now(): void
    {
        Sanctum::actingAs($this->user);

        $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'America/Los_Angeles'));
        $this->getJson(route('api.v1.me'))
            ->assertJsonPath('organizations.0.line.status', 'open')
            ->assertJsonPath('organizations.0.line.until', '7:00 PM');

        $this->travelTo(CarbonImmutable::parse('2026-12-02 21:00', 'America/Los_Angeles'));
        $this->getJson(route('api.v1.me'))
            ->assertJsonPath('organizations.0.line.status', 'after_hours')
            ->assertJsonPath('organizations.0.line.until', null);
    }

    public function test_lists_open_conversations_and_searches(): void
    {
        Sanctum::actingAs($this->user);
        Conversation::factory()->for($this->organization)->create(['contact_name' => 'Archived Person', 'status' => 'archived']);

        $this->getJson($this->api('conversations.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Moshe Cohen');

        $this->getJson($this->api('conversations.index', ['search' => 'nobody']))->assertJsonCount(0, 'data');
        $this->getJson($this->api('conversations.index', ['status' => 'archived']))->assertJsonPath('data.0.name', 'Archived Person');
    }

    public function test_non_members_cannot_see_an_organization(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson($this->api('conversations.index'))->assertNotFound();
    }

    public function test_a_conversation_from_another_organization_is_not_reachable(): void
    {
        Sanctum::actingAs($this->user);
        $other = Conversation::factory()->create();

        $this->getJson($this->api('conversations.show', ['conversation' => $other->id]))->assertNotFound();
    }

    public function test_conversation_timeline_merges_texts_and_voicemails_in_order(): void
    {
        Sanctum::actingAs($this->user);
        $this->travel(1)->minutes();
        Voicemail::create(['organization_id' => $this->organization->id, 'conversation_id' => $this->conversation->id, 'recording_sid' => 'RE1', 'recording_url' => 'https://x/RE1', 'duration' => 20, 'from' => $this->conversation->phone]);

        $this->getJson($this->api('conversations.show', ['conversation' => $this->conversation->id]))
            ->assertOk()
            ->assertJsonPath('conversation.name', 'Moshe Cohen')
            ->assertJsonPath('timeline.0.type', 'message')
            ->assertJsonPath('timeline.1.type', 'voicemail');
    }

    public function test_gifts_show_in_the_donors_conversation(): void
    {
        Sanctum::actingAs($this->user);
        $this->travel(1)->minutes();
        Donation::factory()->for($this->organization)->create([
            'conversation_id' => $this->conversation->id, 'amount_cents' => 3600, 'source' => 'text', 'card_brand' => 'Visa', 'card_last4' => '4242', 'receipt_sent_at' => now(),
        ]);
        Donation::factory()->for($this->organization)->create(['conversation_id' => $this->conversation->id, 'status' => 'pending']);

        $this->getJson($this->api('conversations.show', ['conversation' => $this->conversation->id]))
            ->assertOk()
            ->assertJsonCount(2, 'timeline')
            ->assertJsonPath('timeline.1.type', 'donation')
            ->assertJsonPath('timeline.1.amount', '$36')
            ->assertJsonPath('timeline.1.source', 'Text')
            ->assertJsonPath('timeline.1.card', 'Visa ending 4242')
            ->assertJsonPath('timeline.1.receipt_sent', true);
    }

    public function test_the_person_panel_sums_their_gifts_and_shows_a_monthly_gift(): void
    {
        Sanctum::actingAs($this->user);
        Donation::factory()->for($this->organization)->create(['conversation_id' => $this->conversation->id, 'amount_cents' => 3600]);
        Donation::factory()->for($this->organization)->create(['conversation_id' => $this->conversation->id, 'amount_cents' => 1850]);
        Donation::factory()->for($this->organization)->create(['conversation_id' => $this->conversation->id, 'amount_cents' => 10000, 'status' => 'declined']);
        RecurringGift::factory()->for($this->organization)->create(['conversation_id' => $this->conversation->id, 'amount_cents' => 1800, 'status' => 'active']);

        $this->getJson($this->api('conversations.show', ['conversation' => $this->conversation->id]))
            ->assertOk()
            ->assertJsonPath('person.gifts.count', 2)
            ->assertJsonPath('person.gifts.total', '$54.50')
            ->assertJsonPath('person.monthly.amount', '$18')
            ->assertJsonPath('person.monthly.status', 'active');
    }

    public function test_replies_are_blocked_until_texting_is_enabled(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson($this->api('conversations.reply', ['conversation' => $this->conversation->id]), ['body' => 'Hi'])
            ->assertStatus(409)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '10DLC'));

        $this->assertSame(0, Message::where('direction', 'outbound')->count());
    }

    public function test_replies_send_through_twilio_once_enabled(): void
    {
        Sanctum::actingAs($this->user);
        $this->organization->update(['sms_outbound_enabled' => true]);
        $fake = new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMout1', 'status' => 'queued']]);
        $this->app->instance(HttpClient::class, $fake);

        $this->postJson($this->api('conversations.reply', ['conversation' => $this->conversation->id]), ['body' => 'See you Friday'])
            ->assertCreated()
            ->assertJsonPath('data.direction', 'outbound');

        $this->assertDatabaseHas('messages', ['provider_sid' => 'SMout1', 'sent_by_user_id' => $this->user->id, 'body' => 'See you Friday']);
        $this->assertSame($this->conversation->phone, $fake->requests[0]['data']['To']);
        $this->assertSame('+13415550100', $fake->requests[0]['data']['From']);
    }

    public function test_people_who_texted_stop_cannot_be_messaged(): void
    {
        Sanctum::actingAs($this->user);
        $this->organization->update(['sms_outbound_enabled' => true]);
        $this->conversation->update(['opted_out_at' => now()]);

        $this->postJson($this->api('conversations.reply', ['conversation' => $this->conversation->id]), ['body' => 'Hi'])
            ->assertStatus(409)
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'STOP'));
    }

    public function test_texts_and_voicemails_wait_for_a_reply_until_staff_answer(): void
    {
        Sanctum::actingAs($this->user);
        $this->organization->update(['sms_outbound_enabled' => true]);
        $this->app->instance(HttpClient::class, new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMout1', 'status' => 'queued']]));
        $answered = Conversation::factory()->for($this->organization)->create();
        $this->conversation->recordInbound('Is there a minyan tomorrow?');
        $answered->recordInbound('Thanks!');

        $this->postJson($this->api('conversations.reply', ['conversation' => $answered->id]), ['body' => 'You are welcome'])->assertCreated();

        $this->getJson($this->api('conversations.index', ['status' => 'needs_reply']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->conversation->id)
            ->assertJsonPath('data.0.needs_reply', true);
        $this->getJson(route('api.v1.me'))->assertJsonPath('organizations.0.needs_reply', 1);
    }

    public function test_automatic_texts_and_gifts_do_not_change_whether_a_reply_is_needed(): void
    {
        $this->organization->update(['sms_outbound_enabled' => true]);
        $this->app->instance(HttpClient::class, new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMauto', 'status' => 'queued']]));
        $this->conversation->recordInbound('GIVE 18');

        app(MessageSender::class)->sendAutomated($this->conversation, 'Here is your link', 'give_link');
        $this->assertTrue($this->conversation->fresh()->needsReply());

        $giver = Conversation::factory()->for($this->organization)->create();
        $giver->recordInbound('Donation $36', needsReply: false);
        $this->assertFalse($giver->fresh()->needsReply());
    }

    public function test_archiving_clears_the_reply_reminder(): void
    {
        Sanctum::actingAs($this->user);
        $this->conversation->recordInbound('Hello');

        $this->patchJson($this->api('conversations.update', ['conversation' => $this->conversation->id]), ['status' => 'archived'])->assertOk();

        $this->assertNull($this->conversation->fresh()->awaiting_reply_since);
    }

    public function test_saved_replies_are_listed_for_the_organization_only(): void
    {
        Sanctum::actingAs($this->user);
        SavedReply::factory()->for($this->organization)->create(['title' => 'Service times']);
        SavedReply::factory()->create(['title' => 'Somebody else']);

        $this->getJson($this->api('saved-replies.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Service times');
    }

    public function test_team_notes_show_in_the_timeline_without_moving_the_conversation(): void
    {
        Sanctum::actingAs($this->user);
        $this->conversation->forceFill(['last_activity_at' => now()->subDay(), 'last_preview' => 'Shalom'])->save();

        $this->postJson($this->api('conversations.notes.store', ['conversation' => $this->conversation->id]), ['body' => 'Prefers texts to calls.'])
            ->assertCreated()
            ->assertJsonPath('data.type', 'note')
            ->assertJsonPath('data.mine', true);

        $this->getJson($this->api('conversations.show', ['conversation' => $this->conversation->id]))
            ->assertJsonFragment(['type' => 'note', 'body' => 'Prefers texts to calls.', 'written_by' => $this->user->name]);
        $this->assertSame('Shalom', $this->conversation->fresh()->last_preview);
        $this->assertTrue($this->conversation->fresh()->last_activity_at->lessThan(now()->subHours(23)));
    }

    public function test_only_the_writer_can_delete_a_note(): void
    {
        $colleague = User::factory()->create();
        $this->organization->users()->attach($colleague, ['role' => 'staff']);
        $note = ConversationNote::factory()->for($this->conversation)->create(['user_id' => $colleague->id]);
        Sanctum::actingAs($this->user);

        $this->deleteJson($this->api('conversations.notes.destroy', ['conversation' => $this->conversation->id, 'note' => $note->id]))->assertForbidden();

        Sanctum::actingAs($colleague);
        $this->deleteJson($this->api('conversations.notes.destroy', ['conversation' => $this->conversation->id, 'note' => $note->id]))->assertOk();
        $this->assertModelMissing($note);
    }

    public function test_a_note_from_another_conversation_cannot_be_reached(): void
    {
        Sanctum::actingAs($this->user);
        $other = ConversationNote::factory()->for(Conversation::factory()->for($this->organization))->create(['user_id' => $this->user->id]);

        $this->deleteJson($this->api('conversations.notes.destroy', ['conversation' => $this->conversation->id, 'note' => $other->id]))->assertNotFound();
    }

    public function test_blocking_archives_the_conversation_and_unblocking_lifts_it(): void
    {
        Sanctum::actingAs($this->user);
        $this->conversation->recordInbound('Spam');

        $this->postJson($this->api('conversations.block', ['conversation' => $this->conversation->id]))
            ->assertOk()
            ->assertJsonPath('data.blocked', true)
            ->assertJsonPath('data.status', 'archived')
            ->assertJsonPath('data.needs_reply', false);

        $this->deleteJson($this->api('conversations.unblock', ['conversation' => $this->conversation->id]))
            ->assertOk()
            ->assertJsonPath('data.blocked', false);
    }

    public function test_a_conversation_can_be_assigned_to_a_team_member(): void
    {
        $colleague = User::factory()->create(['name' => 'Mushky']);
        $this->organization->users()->attach($colleague, ['role' => 'staff']);
        Sanctum::actingAs($this->user);

        $this->patchJson($this->api('conversations.update', ['conversation' => $this->conversation->id]), ['assigned_user_id' => $colleague->id])
            ->assertOk()
            ->assertJsonPath('data.assigned_to.name', 'Mushky')
            ->assertJsonPath('data.status', 'open');

        Sanctum::actingAs($colleague);
        $this->getJson($this->api('conversations.index', ['status' => 'mine']))->assertJsonCount(1, 'data');
        $this->getJson(route('api.v1.me'))
            ->assertJsonPath('organizations.0.mine', 1)
            ->assertJsonFragment(['id' => $colleague->id, 'name' => 'Mushky']);

        $this->patchJson($this->api('conversations.update', ['conversation' => $this->conversation->id]), ['assigned_user_id' => null])
            ->assertOk()
            ->assertJsonPath('data.assigned_to', null);
    }

    public function test_only_team_members_can_be_assigned(): void
    {
        Sanctum::actingAs($this->user);
        $outsider = User::factory()->create();

        $this->patchJson($this->api('conversations.update', ['conversation' => $this->conversation->id]), ['assigned_user_id' => $outsider->id])
            ->assertJsonValidationErrors('assigned_user_id');
    }

    public function test_reading_and_archiving(): void
    {
        Sanctum::actingAs($this->user);

        $this->postJson($this->api('conversations.read', ['conversation' => $this->conversation->id]))->assertOk();
        $this->assertSame(0, $this->conversation->fresh()->unread_count);

        $this->patchJson($this->api('conversations.update', ['conversation' => $this->conversation->id]), ['status' => 'archived'])
            ->assertOk()
            ->assertJsonPath('data.status', 'archived');
    }

    public function test_a_recheck_that_finds_the_contact_logs_earlier_texts_and_voicemails(): void
    {
        Sanctum::actingAs($this->user);
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'secret-key']);
        $this->conversation->update(['crm_match_status' => 'unmatched']);
        Voicemail::create(['organization_id' => $this->organization->id, 'conversation_id' => $this->conversation->id, 'recording_sid' => 'RE1', 'recording_url' => 'https://x/RE1', 'duration' => 20, 'from' => $this->conversation->phone]);
        Http::fake(['*Phone/get' => Http::response(['values' => [['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]])]);

        $this->postJson($this->api('conversations.rematch', ['conversation' => $this->conversation->id]))->assertOk();

        Queue::assertPushed(SyncMessageToCrm::class, 1);
        Queue::assertPushed(SyncVoicemailToCrm::class, 1);
    }

    private function connectCrmWithSharedNumber(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'secret-key']);
        $this->conversation->update(['crm_match_status' => 'ambiguous', 'contact_name' => null]);
        Http::fake(['*Phone/get' => Http::response(['values' => [
            ['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen', 'contact_id.contact_type' => 'Individual'],
            ['contact_id' => 43, 'contact_id.display_name' => 'Rivka Cohen', 'contact_id.contact_type' => 'Individual'],
        ]])]);
    }

    public function test_lists_the_contacts_that_share_a_number(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCrmWithSharedNumber();

        $this->getJson($this->api('conversations.contact-candidates', ['conversation' => $this->conversation->id]))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.name', 'Rivka Cohen')
            ->assertJsonPath('data.1.current', false);
    }

    public function test_choosing_a_contact_links_the_number_and_logs_earlier_activity(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCrmWithSharedNumber();

        $this->postJson($this->api('conversations.contact', ['conversation' => $this->conversation->id]), ['contact_id' => '43'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Rivka Cohen')
            ->assertJsonPath('data.crm.status', 'matched');

        $this->assertSame('43', $this->conversation->fresh()->crm_contact_id);
        Queue::assertPushed(SyncMessageToCrm::class, 1);
    }

    public function test_only_a_contact_with_this_number_can_be_chosen(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCrmWithSharedNumber();

        $this->postJson($this->api('conversations.contact', ['conversation' => $this->conversation->id]), ['contact_id' => '999'])
            ->assertJsonValidationErrors('contact_id');

        $this->assertSame('ambiguous', $this->conversation->fresh()->crm_match_status);
    }

    private function connectCiviCrm(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'secret-key']);
        $this->conversation->update(['crm_match_status' => 'unmatched', 'contact_name' => null, 'phone' => '+15105553121']);
    }

    public function test_adding_an_unknown_number_to_the_crm_creates_and_links_the_contact(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCiviCrm();
        Http::fake([
            '*Phone/get' => Http::response(['values' => []]),
            '*Contact/create' => Http::response(['values' => [['id' => 88]]]),
        ]);

        $this->postJson($this->api('conversations.create-contact', ['conversation' => $this->conversation->id]), ['first_name' => ' Moshe ', 'last_name' => 'Cohen', 'email' => null])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Moshe Cohen')
            ->assertJsonPath('data.crm.status', 'matched')
            ->assertJsonPath('data.crm.contact_id', '88');

        Queue::assertPushed(SyncMessageToCrm::class, 1);
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), 'Contact/create')) {
                return false;
            }
            $params = json_decode($request['params'], true);

            return $params['values'] === ['contact_type' => 'Individual', 'first_name' => 'Moshe', 'last_name' => 'Cohen', 'source' => 'Shluchim Connect']
                && $params['chain']['phone'][2]['values']['phone'] === '(510) 555-3121'
                && $params['chain']['phone'][2]['values']['phone_type_id:name'] === 'Mobile'
                && ! isset($params['chain']['email']);
        });
    }

    public function test_an_email_is_added_with_the_new_contact_when_given(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCiviCrm();
        Http::fake([
            '*Phone/get' => Http::response(['values' => []]),
            '*Contact/create' => Http::response(['values' => [['id' => 88]]]),
        ]);

        $this->postJson($this->api('conversations.create-contact', ['conversation' => $this->conversation->id]), ['first_name' => 'Moshe', 'last_name' => 'Cohen', 'email' => 'moshe@example.com'])
            ->assertCreated();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'Contact/create')
            && json_decode($request['params'], true)['chain']['email'][2]['values']['email'] === 'moshe@example.com');
    }

    public function test_adding_a_contact_needs_a_name_and_a_valid_email_if_one_is_given(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCiviCrm();
        Http::fake();

        $this->postJson($this->api('conversations.create-contact', ['conversation' => $this->conversation->id]), ['first_name' => '', 'email' => 'not-an-email'])
            ->assertJsonValidationErrors(['first_name', 'last_name', 'email']);

        Http::assertNothingSent();
    }

    public function test_a_contact_added_to_the_crm_in_the_meantime_is_linked_instead_of_duplicated(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCiviCrm();
        Http::fake(['*Phone/get' => Http::response(['values' => [['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]])]);

        $this->postJson($this->api('conversations.create-contact', ['conversation' => $this->conversation->id]), ['first_name' => 'Moshe', 'last_name' => 'Cohen'])
            ->assertOk()
            ->assertJsonPath('data.crm.contact_id', '42');

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'Contact/create'));
    }

    public function test_a_number_shared_by_several_contacts_is_not_added_again(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCrmWithSharedNumber();

        $this->postJson($this->api('conversations.create-contact', ['conversation' => $this->conversation->id]), ['first_name' => 'Moshe', 'last_name' => 'Cohen'])
            ->assertConflict();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), 'Contact/create'));
    }

    public function test_the_crms_reason_is_shown_when_it_refuses_the_new_contact(): void
    {
        Sanctum::actingAs($this->user);
        $this->connectCiviCrm();
        Http::fake([
            '*Phone/get' => Http::response(['values' => []]),
            '*Contact/create' => Http::response(['error_code' => 1, 'error_message' => 'Permission denied'], 403),
        ]);

        $this->postJson($this->api('conversations.create-contact', ['conversation' => $this->conversation->id]), ['first_name' => 'Moshe', 'last_name' => 'Cohen'])
            ->assertStatus(502)
            ->assertJsonPath('message', 'CiviCRM Contact.create failed: Permission denied');

        $this->assertSame('unmatched', $this->conversation->fresh()->crm_match_status);
    }

    public function test_conversations_say_whether_a_crm_is_connected(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson($this->api('conversations.show', ['conversation' => $this->conversation->id]))
            ->assertJsonPath('conversation.crm.connected', false);

        $this->connectCiviCrm();

        $this->getJson($this->api('conversations.show', ['conversation' => $this->conversation->id]))
            ->assertJsonPath('conversation.crm.connected', true);
    }
}
