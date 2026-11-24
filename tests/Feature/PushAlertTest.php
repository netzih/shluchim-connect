<?php

namespace Tests\Feature;

use App\Jobs\SendPushAlert;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\WebPushGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeWebPushGateway;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class PushAlertTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $member;

    private FakeWebPushGateway $push;

    protected function setUp(): void
    {
        parent::setUp();

        $this->push = new FakeWebPushGateway;
        $this->app->instance(WebPushGateway::class, $this->push);

        $this->organization = Organization::factory()->create();
        $this->member = User::factory()->create();
        $this->organization->users()->attach($this->member, ['role' => 'staff']);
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

    private function textIn(string $sid = 'SM1', string $body = 'Is there a minyan tonight?'): TestResponse
    {
        return $this->twilioPost('sms.incoming', ['MessageSid' => $sid, 'From' => '+15105553121', 'To' => '+13415550100', 'Body' => $body]);
    }

    public function test_a_new_text_alerts_members_with_the_sender_and_message(): void
    {
        $device = PushSubscription::factory()->for($this->member)->create();
        PushSubscription::factory()->create(); // someone outside the organization
        Conversation::factory()->for($this->organization)->create(['phone' => '+15105553121', 'contact_name' => 'Moshe Cohen']);

        $this->textIn()->assertOk();

        $this->assertCount(1, $this->push->sent);
        $this->assertSame([$device->endpoint], $this->push->sent[0]['endpoints']);
        $payload = $this->push->sent[0]['payload'];
        $this->assertSame('Moshe Cohen', $payload['title']);
        $this->assertSame('Is there a minyan tonight?', $payload['body']);
        $this->assertStringStartsWith('/app/c/', $payload['url']);
        $this->assertStringEndsWith('?org='.$this->organization->slug, $payload['url']);
        $this->assertSame(1, $payload['badge']);
        $this->assertNotNull($device->fresh()->last_sent_at);
    }

    public function test_a_repeated_twilio_webhook_does_not_alert_twice(): void
    {
        Bus::fake([SendPushAlert::class]);

        $this->textIn();
        $this->textIn();

        Bus::assertDispatchedAfterResponseTimes(SendPushAlert::class, 1);
    }

    public function test_devices_that_turned_texts_off_are_skipped(): void
    {
        PushSubscription::factory()->for($this->member)->create(['notify_texts' => false]);

        $this->textIn();

        $this->assertSame([], $this->push->sent);
    }

    public function test_a_voicemail_alerts_with_the_caller_and_mailbox(): void
    {
        PushSubscription::factory()->for($this->member)->create(['notify_texts' => false]);
        $rabbi = Extension::factory()->for($this->organization)->create(['digit' => 2, 'name' => 'Rabbi Test']);
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA1', 'from' => '+15105553121']);

        $this->twilioPost('voice.recording', [
            'CallSid' => 'CA1', 'RecordingSid' => 'RE1', 'RecordingUrl' => 'https://api.twilio.com/rec/RE1', 'RecordingDuration' => '42', 'RecordingStatus' => 'completed',
        ], ['extension' => $rabbi->id])->assertNoContent();

        $payload = $this->push->sent[0]['payload'];
        $this->assertSame('Voicemail from (510) 555-3121', $payload['title']);
        $this->assertSame('For Rabbi Test · 00:42', $payload['body']);
    }

    public function test_expired_devices_are_removed(): void
    {
        $device = PushSubscription::factory()->for($this->member)->create();
        $this->push->expire = [$device->endpoint];

        $this->textIn();

        $this->assertModelMissing($device);
    }

    public function test_a_device_can_subscribe_change_choices_and_unsubscribe(): void
    {
        Sanctum::actingAs($this->member);
        $endpoint = 'https://web.push.apple.com/device-1';
        $keys = ['p256dh' => 'public-key', 'auth' => 'auth-secret'];

        $this->getJson(route('api.v1.me'))->assertJsonPath('push_public_key', 'test-public-key');

        $this->putJson(route('api.v1.push.store'), ['endpoint' => $endpoint, 'keys' => $keys])
            ->assertOk()
            ->assertJsonPath('subscription', ['texts' => true, 'voicemails' => true]);

        $this->putJson(route('api.v1.push.store'), ['endpoint' => $endpoint, 'keys' => $keys, 'texts' => false])
            ->assertJsonPath('subscription.texts', false);

        $this->getJson(route('api.v1.push.show', ['endpoint' => $endpoint]))->assertJsonPath('subscription.voicemails', true);
        $this->assertSame(1, PushSubscription::count());

        $this->postJson(route('api.v1.push.test'), ['endpoint' => $endpoint])->assertOk();
        $this->assertSame('Alerts are on', $this->push->sent[0]['payload']['title']);

        $this->deleteJson(route('api.v1.push.destroy'), ['endpoint' => $endpoint])->assertNoContent();
        $this->assertSame(0, PushSubscription::count());
    }

    public function test_endpoints_must_be_https(): void
    {
        Sanctum::actingAs($this->member);

        $this->putJson(route('api.v1.push.store'), ['endpoint' => 'http://evil.test/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']])
            ->assertJsonValidationErrors('endpoint');
    }

    public function test_one_user_cannot_see_or_remove_another_users_device(): void
    {
        $device = PushSubscription::factory()->create();
        Sanctum::actingAs($this->member);

        $this->getJson(route('api.v1.push.show', ['endpoint' => $device->endpoint]))->assertJsonPath('subscription', null);
        $this->deleteJson(route('api.v1.push.destroy'), ['endpoint' => $device->endpoint]);
        $this->postJson(route('api.v1.push.test'), ['endpoint' => $device->endpoint])->assertNotFound();

        $this->assertModelExists($device);
    }
}
