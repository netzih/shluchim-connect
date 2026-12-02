<?php

namespace Tests\Feature;

use App\Filament\Pages\Announcements as AnnouncementsPage;
use App\Jobs\SendAutomatedText;
use App\Models\Announcement;
use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Announcements;
use App\Services\LineSchedule;
use App\Services\MessageSender;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;
use Twilio\Security\RequestValidator;

class AnnouncementsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->organization = Organization::factory()->create(['name' => 'Chabad House', 'sms_active' => true, 'sms_outbound_enabled' => true]);
    }

    private function turnOn(): void
    {
        $this->organization->forceFill(['announcements_enabled_at' => now()])->save();
    }

    private function textIn(string $body, string $from = '+14155550123'): TestResponse
    {
        $url = route('sms.incoming', ['provider' => 'twilio', 'organization' => $this->organization]);
        $params = ['MessageSid' => 'SM'.fake()->unique()->numerify('######'), 'From' => $from, 'To' => '+13415550100', 'Body' => $body, 'NumMedia' => '0'];
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    public function test_join_is_an_ordinary_text_while_announcements_are_off(): void
    {
        $this->textIn('JOIN');

        $conversation = Conversation::sole();
        $this->assertNull($conversation->subscribed_at);
        $this->assertTrue($conversation->needsReply());
        Queue::assertNotPushed(SendAutomatedText::class);
    }

    public function test_texting_join_signs_up_with_a_confirmation_and_stop_leaves(): void
    {
        $this->turnOn();

        $this->textIn('join ')->assertOk();

        $conversation = Conversation::sole();
        $this->assertNotNull($conversation->subscribed_at);
        $this->assertFalse($conversation->needsReply());
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->automation === 'announcement_join'
            && str_contains($job->body, 'signed up for announcements')
            && str_contains($job->body, 'STOP to opt out'));

        $this->textIn('STOP');
        $this->assertNull($conversation->fresh()->subscribed_at);
    }

    public function test_an_announcement_goes_only_to_people_still_signed_up(): void
    {
        $this->turnOn();
        $member = Conversation::factory()->for($this->organization)->create(['subscribed_at' => now()]);
        Conversation::factory()->for($this->organization)->create(['subscribed_at' => now(), 'opted_out_at' => now()]);
        Conversation::factory()->for($this->organization)->create(['subscribed_at' => now(), 'blocked_at' => now()]);
        Conversation::factory()->for($this->organization)->create();

        $announcement = app(Announcements::class)->send($this->organization, User::factory()->create(), 'Menorah lighting Sunday at 4:30.');

        $this->assertSame(1, $announcement->recipients_count);
        Queue::assertPushed(SendAutomatedText::class, 1);
        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->conversation->is($member)
            && $job->body === 'Chabad House: Menorah lighting Sunday at 4:30. Reply STOP to opt out.');
    }

    public function test_an_announcement_text_does_not_move_the_conversation_in_the_inbox(): void
    {
        $this->turnOn();
        $this->app->instance(HttpClient::class, new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMann', 'status' => 'queued']]));
        $member = Conversation::factory()->for($this->organization)->create(['subscribed_at' => now(), 'last_activity_at' => now()->subWeek(), 'last_preview' => 'Thanks!']);

        (new SendAutomatedText($member, 'Chabad House: Hello. Reply STOP to opt out.', Announcements::AUTOMATION))->handle(app(LineSchedule::class), app(MessageSender::class));

        $this->assertDatabaseHas('messages', ['conversation_id' => $member->id, 'automation' => 'announcement']);
        $this->assertSame('Thanks!', $member->fresh()->last_preview);
    }

    public function test_waiting_announcements_are_dropped_when_announcements_are_turned_off(): void
    {
        $fake = new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMann', 'status' => 'queued']]);
        $this->app->instance(HttpClient::class, $fake);
        $member = Conversation::factory()->for($this->organization)->create(['subscribed_at' => now()]);

        (new SendAutomatedText($member, 'Hello', Announcements::AUTOMATION))->handle(app(LineSchedule::class), app(MessageSender::class));

        $this->assertSame([], $fake->requests);
    }

    public function test_an_admin_must_confirm_an_approved_campaign_to_turn_announcements_on(): void
    {
        $owner = User::factory()->create();
        $this->organization->users()->attach($owner, ['role' => 'owner']);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->organization);
        Filament::bootCurrentPanel();
        Conversation::factory()->for($this->organization)->create(['subscribed_at' => now()]);

        Livewire::test(AnnouncementsPage::class)
            ->callAction('turnOn', ['confirm' => false])
            ->assertHasActionErrors(['confirm']);
        $this->assertNull($this->organization->fresh()->announcements_enabled_at);

        Livewire::test(AnnouncementsPage::class)
            ->callAction('turnOn', ['confirm' => true])
            ->assertHasNoActionErrors();
        $this->assertSame($owner->id, $this->organization->fresh()->announcements_enabled_by);

        Livewire::test(AnnouncementsPage::class)
            ->set('data.body', 'Menorah lighting Sunday at 4:30.')
            ->call('send');

        $this->assertSame(1, Announcement::sole()->recipients_count);
        Queue::assertPushed(SendAutomatedText::class, 1);
    }
}
