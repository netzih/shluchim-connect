<?php

namespace Tests\Feature;

use App\Events\InboxChanged;
use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use App\Models\Voicemail;
use App\Services\InboxUpdates;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class LiveInboxTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->organization = Organization::factory()->create();
        $this->user = User::factory()->create();
        $this->organization->users()->attach($this->user, ['role' => 'staff']);
    }

    /**
     * Switches broadcasting to a Reverb server and registers the app's channels on it.
     */
    private function useReverb(string $host = '127.0.0.1', int $port = 8080): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => '1001',
            'broadcasting.connections.reverb.options.host' => $host,
            'broadcasting.connections.reverb.options.port' => $port,
            'broadcasting.connections.reverb.options.scheme' => 'http',
            'broadcasting.connections.reverb.options.useTLS' => false,
            'broadcasting.connections.reverb.client.path' => '/reverb',
        ]);

        require base_path('routes/channels.php');
    }

    private function authorizeChannel(Organization $organization): TestResponse
    {
        return $this->postJson('/api/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-organizations.'.$organization->id,
        ]);
    }

    public function test_an_incoming_text_announces_one_change_after_the_request(): void
    {
        Event::fake([InboxChanged::class]);
        $params = ['MessageSid' => 'SM1', 'From' => '+14155550123', 'To' => '+13415550100', 'Body' => 'Shalom', 'NumMedia' => '0'];
        $url = route('sms.incoming', ['provider' => 'twilio', 'organization' => $this->organization]);
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        $this->post($url, $params, ['X-Twilio-Signature' => $signature])->assertOk();

        $conversation = Conversation::sole();
        Event::assertDispatchedTimes(InboxChanged::class, 1);
        Event::assertDispatched(InboxChanged::class, fn (InboxChanged $event): bool => $event->organizationId === $this->organization->id
            && $event->conversationIds === [$conversation->id]
            && ! $event->voicemailsChanged
            && $event->broadcastOn()[0]->name === 'private-organizations.'.$this->organization->id);
    }

    public function test_a_new_voicemail_also_refreshes_the_voicemail_list(): void
    {
        Event::fake([InboxChanged::class]);
        $conversation = Conversation::factory()->for($this->organization)->create();

        Voicemail::create(['organization_id' => $this->organization->id, 'conversation_id' => $conversation->id, 'recording_sid' => 'RE1', 'recording_url' => 'https://example.com/RE1', 'from' => '+14155550123', 'duration' => 12]);
        app(InboxUpdates::class)->flush();

        Event::assertDispatched(InboxChanged::class, fn (InboxChanged $event): bool => $event->conversationIds === [$conversation->id] && $event->voicemailsChanged);
    }

    public function test_saving_without_changes_announces_nothing(): void
    {
        $conversation = Conversation::factory()->for($this->organization)->create();
        app(InboxUpdates::class)->flush();
        Event::fake([InboxChanged::class]);

        $conversation->save();
        app(InboxUpdates::class)->flush();

        Event::assertNotDispatched(InboxChanged::class);
    }

    public function test_only_members_can_listen_to_an_organizations_inbox(): void
    {
        $this->useReverb();
        $otherOrganization = Organization::factory()->create();

        $this->authorizeChannel($this->organization)->assertUnauthorized();

        Sanctum::actingAs($this->user);
        $this->authorizeChannel($this->organization)->assertOk()->assertJsonStructure(['auth']);
        $this->authorizeChannel($otherOrganization)->assertForbidden();
    }

    public function test_me_tells_the_inbox_where_to_connect_only_when_reverb_is_on(): void
    {
        Sanctum::actingAs($this->user);

        $this->getJson(route('api.v1.me'))->assertOk()->assertJsonPath('live', null);

        $this->useReverb();

        $this->getJson(route('api.v1.me'))
            ->assertOk()
            ->assertJsonPath('organizations.0.id', $this->organization->id)
            ->assertJsonPath('live.key', 'test-key')
            ->assertJsonPath('live.host', null)
            ->assertJsonPath('live.path', '/reverb')
            ->assertJsonMissingPath('live.secret');
    }

    public function test_a_stopped_reverb_server_is_reported_without_breaking_anything(): void
    {
        Exceptions::fake();
        $this->useReverb(port: 1);

        Conversation::factory()->for($this->organization)->create();
        app(InboxUpdates::class)->flush();

        Exceptions::assertReported(BroadcastException::class);
    }
}
