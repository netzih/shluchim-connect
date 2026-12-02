<?php

namespace Tests\Feature;

use App\Jobs\SyncMessageToCrm;
use App\Jobs\SyncVoicemailToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class SmsFlowTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->organization = Organization::factory()->create();
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $query
     */
    private function twilioPost(string $route, array $params, array $query = []): TestResponse
    {
        $url = route($route, ['provider' => 'twilio', 'organization' => $this->organization, ...$query]);
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function textIn(string $body, string $sid = 'SM1', array $extra = []): TestResponse
    {
        return $this->twilioPost('sms.incoming', ['MessageSid' => $sid, 'From' => '+14155550123', 'To' => '+13415550100', 'Body' => $body, 'NumMedia' => '0', ...$extra]);
    }

    public function test_incoming_text_lands_in_the_inbox_without_an_auto_reply(): void
    {
        $this->textIn('Hi Rabbi, is there a minyan Friday?')
            ->assertOk()
            ->assertDontSee('<Message', false);

        $conversation = Conversation::sole();
        $this->assertSame('+14155550123', $conversation->phone);
        $this->assertSame(1, $conversation->unread_count);
        $this->assertSame('Hi Rabbi, is there a minyan Friday?', $conversation->last_preview);
        $this->assertDatabaseHas('messages', ['provider_sid' => 'SM1', 'direction' => 'inbound']);
        Queue::assertPushed(SyncMessageToCrm::class);
    }

    public function test_texts_from_a_blocked_number_stay_out_of_the_inbox(): void
    {
        Conversation::factory()->for($this->organization)->create(['phone' => '+14155550123'])->block();

        $this->textIn('Buy cheap watches')->assertOk();

        $conversation = Conversation::sole();
        $this->assertSame('archived', $conversation->status);
        $this->assertSame(0, $conversation->unread_count);
        $this->assertDatabaseHas('messages', ['provider_sid' => 'SM1']);
        Queue::assertNotPushed(SyncMessageToCrm::class);
    }

    public function test_a_text_with_spaces_around_it_passes_the_signature_check(): void
    {
        $this->textIn(' See you Sunday ')->assertOk();

        $this->assertSame(1, Message::count());
    }

    public function test_twilio_retries_do_not_duplicate_messages(): void
    {
        $this->textIn('Hello');
        $this->textIn('Hello');

        $this->assertSame(1, Message::count());
        $this->assertSame(1, Conversation::sole()->unread_count);
        Queue::assertPushed(SyncMessageToCrm::class, 1);
    }

    public function test_texts_from_the_same_number_share_a_conversation_and_reopen_it(): void
    {
        $this->textIn('One', 'SM1');
        Conversation::sole()->update(['status' => 'archived', 'unread_count' => 0]);
        $this->textIn('Two', 'SM2');

        $conversation = Conversation::sole();
        $this->assertSame('open', $conversation->status);
        $this->assertSame(1, $conversation->unread_count);
        $this->assertSame(2, $conversation->messages()->count());
    }

    public function test_picture_messages_keep_their_attachments(): void
    {
        $this->textIn('', 'SM1', ['NumMedia' => '1', 'MediaUrl0' => 'https://api.twilio.com/media/ME1', 'MediaContentType0' => 'image/jpeg']);

        $this->assertSame([['url' => 'https://api.twilio.com/media/ME1', 'content_type' => 'image/jpeg']], Message::sole()->media);
        $this->assertSame('📎 Attachment', Conversation::sole()->last_preview);
    }

    public function test_stop_opts_out_and_start_opts_back_in(): void
    {
        $this->textIn('Stop', 'SM1');
        $this->assertTrue(Conversation::sole()->isOptedOut());

        $this->textIn('START', 'SM2');
        $this->assertFalse(Conversation::sole()->isOptedOut());
    }

    public function test_delivery_updates_are_recorded(): void
    {
        $message = Message::factory()->outbound()->for(Conversation::factory()->for($this->organization))->create(['organization_id' => $this->organization->id, 'provider_sid' => 'SM9', 'status' => 'queued']);

        $this->twilioPost('sms.status', ['MessageSid' => 'SM9', 'MessageStatus' => 'undelivered', 'ErrorCode' => '30034'])->assertNoContent();

        $this->assertSame('undelivered', $message->fresh()->status);
        $this->assertSame('30034', $message->fresh()->error_code);
    }

    public function test_voicemails_join_the_callers_conversation_and_go_to_the_crm(): void
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA1', 'from' => '+14155550123']);

        $this->twilioPost('voice.recording', ['CallSid' => 'CA1', 'RecordingSid' => 'RE1', 'RecordingUrl' => 'https://api.twilio.com/rec/RE1', 'RecordingDuration' => '15', 'RecordingStatus' => 'completed'])->assertNoContent();

        $conversation = Conversation::sole();
        $this->assertSame('+14155550123', $conversation->phone);
        $this->assertSame(1, $conversation->voicemails()->count());
        $this->assertStringContainsString('Voicemail', $conversation->last_preview);
        Queue::assertPushed(SyncVoicemailToCrm::class);
    }
}
