<?php

namespace Tests\Feature;

use App\Jobs\SyncMessageToCrm;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Models\User;
use App\Services\MessageSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SignsTelnyxWebhooks;
use Tests\TestCase;

/**
 * Texting for an organization on Telnyx: JSON events in, the v2 messages API out.
 */
class TelnyxMessagingTest extends TestCase
{
    use RefreshDatabase;
    use SignsTelnyxWebhooks;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake([SyncMessageToCrm::class]);
        $this->makeTelnyxKeys();
        $this->organization = Organization::factory()->telnyx($this->telnyxPublicKey)->create();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>|null  $headers
     */
    private function event(string $type, array $payload, ?array $headers = null): TestResponse
    {
        $url = route('messaging', ['provider' => 'telnyx', 'organization' => $this->organization]);

        return $this->telnyxJsonPost($url, [
            'data' => ['event_type' => $type, 'id' => fake()->uuid(), 'record_type' => 'event', 'payload' => $payload],
            'meta' => ['attempt' => 1],
        ], $headers);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function textIn(string $text, string $id = 'msg-1', array $extra = []): TestResponse
    {
        return $this->event('message.received', [
            'id' => $id,
            'direction' => 'inbound',
            'from' => ['phone_number' => '+14155550123', 'carrier' => 'T-Mobile USA', 'line_type' => 'Wireless'],
            'to' => [['phone_number' => '+13415550100', 'status' => 'webhook_delivered']],
            'text' => $text,
            'media' => [],
            ...$extra,
        ]);
    }

    public function test_an_incoming_text_lands_in_the_inbox_once(): void
    {
        $this->textIn('Is there a minyan tonight?')->assertNoContent();
        $this->textIn('Is there a minyan tonight?')->assertNoContent(); // Telnyx retried

        $message = Message::sole();
        $this->assertSame('inbound', $message->direction);
        $this->assertSame('msg-1', $message->provider_sid);
        $this->assertSame('+14155550123', $message->conversation->phone);
        $this->assertSame(1, $message->conversation->unread_count);
        Queue::assertPushed(SyncMessageToCrm::class, 1);
    }

    public function test_pictures_are_copied_because_telnyx_links_expire(): void
    {
        Storage::fake('local');
        Http::fake(['media.telnyx.example/*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg'])]);

        $this->textIn('', 'msg-2', ['media' => [['url' => 'https://media.telnyx.example/abc.jpg', 'content_type' => 'image/jpeg', 'size' => 8]]]);

        $message = Message::sole();
        $this->assertSame('📎 Attachment', $message->conversation->last_preview);
        $this->assertSame("media/{$this->organization->uuid}/{$message->id}-0", $message->media[0]['path']);
        Storage::disk('local')->assertExists($message->media[0]['path']);

        $user = User::factory()->create();
        $this->organization->users()->attach($user, ['role' => 'staff']);
        Sanctum::actingAs($user);
        Http::fake(fn () => throw new \RuntimeException('No request expected.'));

        $this->get(route('api.v1.messages.media', ['organization' => $this->organization->slug, 'message' => $message, 'index' => 0]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    public function test_stop_and_start_are_tracked(): void
    {
        $this->textIn('STOP', 'msg-3');
        $conversation = Conversation::sole();
        $this->assertTrue($conversation->isOptedOut());

        $this->textIn('start', 'msg-4');
        $this->assertFalse($conversation->fresh()->isOptedOut());
    }

    public function test_delivery_updates_use_the_inbox_status_words(): void
    {
        $conversation = Conversation::forPhone($this->organization, '+14155550123');
        $message = Message::factory()->for($conversation)->create([
            'organization_id' => $this->organization->id,
            'direction' => 'outbound',
            'provider_sid' => 'out-1',
            'status' => 'queued',
        ]);

        $this->event('message.sent', ['id' => 'out-1', 'to' => [['phone_number' => '+14155550123', 'status' => 'sent']]])->assertNoContent();
        $this->assertSame('sent', $message->fresh()->status);

        $this->event('message.finalized', [
            'id' => 'out-1',
            'to' => [['phone_number' => '+14155550123', 'status' => 'delivery_failed']],
            'errors' => [['code' => '40002', 'title' => 'Blocked as spam']],
        ])->assertNoContent();

        $message->refresh();
        $this->assertSame('undelivered', $message->status);
        $this->assertSame('40002', $message->error_code);
    }

    public function test_unsigned_events_are_rejected(): void
    {
        $this->event('message.received', ['id' => 'msg-5', 'from' => ['phone_number' => '+14155550123'], 'text' => 'hi'], headers: [])->assertForbidden();

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_replies_are_sent_through_telnyx(): void
    {
        Http::fake(['api.telnyx.com/v2/messages' => Http::response(['data' => ['id' => 'out-2', 'to' => [['status' => 'queued']]]])]);
        $this->organization->update(['sms_outbound_enabled' => true]);
        $conversation = Conversation::forPhone($this->organization, '+14155550123');

        $message = app(MessageSender::class)->send($conversation, 'Yes, at 7:15.', User::factory()->create());

        $this->assertSame('out-2', $message->provider_sid);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.telnyx.com/v2/messages'
            && $request->hasHeader('Authorization', 'Bearer KEYtest')
            && $request['from'] === '+13415550100'
            && $request['to'] === '+14155550123'
            && $request['text'] === 'Yes, at 7:15.'
            && $request['webhook_url'] === route('messaging', ['provider' => 'telnyx', 'organization' => $this->organization]));
    }
}
