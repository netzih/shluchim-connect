<?php

namespace Tests\Feature;

use App\Jobs\EmailVoicemailAlert;
use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use App\Models\Voicemail;
use App\Notifications\VoicemailReceived;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VoicemailEmailTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $everything;

    private User $emergenciesOnly;

    private User $noEmails;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create(['name' => 'Chabad Test Center']);
        $this->everything = User::factory()->create();
        $this->emergenciesOnly = User::factory()->create();
        $this->noEmails = User::factory()->create();
        $this->organization->users()->attach($this->everything, ['role' => 'staff', 'email_voicemails' => 'all']);
        $this->organization->users()->attach($this->emergenciesOnly, ['role' => 'owner', 'email_voicemails' => 'emergency']);
        $this->organization->users()->attach($this->noEmails, ['role' => 'staff']);
    }

    private function voicemail(array $attributes = []): Voicemail
    {
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+14155550123', 'contact_name' => 'Moshe Cohen']);

        return Voicemail::create([
            'organization_id' => $this->organization->id, 'conversation_id' => $conversation->id,
            'recording_sid' => 'RE1', 'recording_url' => 'https://api.twilio.com/rec/RE1', 'duration' => 42, 'from' => '+14155550123',
            ...$attributes,
        ]);
    }

    public function test_voicemails_are_emailed_with_the_recording_to_members_who_want_every_one(): void
    {
        Notification::fake();
        Http::fake(['api.twilio.com/*' => Http::response('mp3-bytes')]);
        $voicemail = $this->voicemail(['transcript' => 'Please call me back.']);

        (new EmailVoicemailAlert($voicemail))->handle();

        Notification::assertSentTo($this->everything, VoicemailReceived::class, function (VoicemailReceived $notification) {
            $mail = $notification->toMail($this->everything);

            return $notification->audio === 'mp3-bytes'
                && $mail->subject === 'Voicemail from Moshe Cohen'
                && str_contains(implode(' ', $mail->introLines), 'Please call me back.')
                && count($mail->rawAttachments) === 1;
        });
        Notification::assertNotSentTo([$this->emergenciesOnly, $this->noEmails], VoicemailReceived::class);
        $this->assertNotNull($voicemail->fresh()->emailed_at);
    }

    public function test_emergency_voicemails_also_go_to_members_who_want_emergencies(): void
    {
        Notification::fake();
        Http::fake(['api.twilio.com/*' => Http::response('mp3-bytes')]);

        (new EmailVoicemailAlert($this->voicemail(['emergency' => true])))->handle();

        Notification::assertSentTo([$this->everything, $this->emergenciesOnly], VoicemailReceived::class,
            fn (VoicemailReceived $notification): bool => str_starts_with($notification->toMail($this->everything)->subject, '🚨 Emergency voicemail'));
        Notification::assertNotSentTo($this->noEmails, VoicemailReceived::class);
    }

    public function test_each_voicemail_is_emailed_once(): void
    {
        Notification::fake();
        Http::fake(['api.twilio.com/*' => Http::response('mp3-bytes')]);
        $voicemail = $this->voicemail();

        (new EmailVoicemailAlert($voicemail))->handle();
        (new EmailVoicemailAlert($voicemail))->handle();

        Notification::assertSentToTimes($this->everything, VoicemailReceived::class, 1);
    }

    public function test_the_email_still_goes_out_when_the_recording_cannot_be_fetched(): void
    {
        Notification::fake();
        Http::fake(['api.twilio.com/*' => Http::response('', 404)]);
        Sleep::fake();

        (new EmailVoicemailAlert($this->voicemail()))->handle();

        Notification::assertSentTo($this->everything, VoicemailReceived::class, fn (VoicemailReceived $notification): bool => $notification->audio === null);
    }

    public function test_members_choose_voicemail_emails_per_organization(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->noEmails);
        $url = route('api.v1.email-alerts', ['organization' => $this->organization->slug]);

        $this->patchJson($url, ['email_voicemails' => 'emergency'])->assertOk();
        $this->patchJson($url, ['email_voicemails' => 'sometimes'])->assertUnprocessable();

        $this->assertSame('emergency', $this->organization->users()->whereKey($this->noEmails)->first()->pivot->email_voicemails);
        $this->getJson(route('api.v1.me'))->assertJsonPath('organizations.0.email_voicemails', 'emergency');
    }

    public function test_outsiders_cannot_change_an_organizations_email_settings(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson(route('api.v1.email-alerts', ['organization' => $this->organization->slug]), ['email_voicemails' => 'all'])
            ->assertNotFound();
    }
}
