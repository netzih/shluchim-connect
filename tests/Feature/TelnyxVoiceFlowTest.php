<?php

namespace Tests\Feature;

use App\Jobs\SyncVoicemailToCrm;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\Voicemail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\SignsTelnyxWebhooks;
use Tests\TestCase;

/**
 * The same phone menu, served as TeXML to an organization on Telnyx.
 */
class TelnyxVoiceFlowTest extends TestCase
{
    use RefreshDatabase;
    use SignsTelnyxWebhooks;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTelnyxKeys();
        $this->organization = Organization::factory()->telnyx($this->telnyxPublicKey)->create(['name' => 'Chabad Test Center']);
        Extension::factory()->for($this->organization)->create(['digit' => 1, 'name' => 'Rabbi Test', 'phone' => '+15105550001']);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'America/Los_Angeles')); // Monday, office hours
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $query
     * @param  array<string, string>|null  $headers
     */
    private function telnyxPost(string $step, array $params = [], array $query = [], ?array $headers = null, string $routePrefix = 'voice'): TestResponse
    {
        $url = route("{$routePrefix}.{$step}", ['provider' => 'telnyx', 'organization' => $this->organization, ...$query]);
        $params = ['CallSid' => 'v3:abc123', 'From' => '+14155550123', 'To' => '+13415550100', 'AccountSid' => 'acct-1', ...$params];

        return $this->telnyxFormPost($url, $params, $headers);
    }

    public function test_plays_the_menu_with_links_back_to_the_telnyx_urls(): void
    {
        $prefix = "/telnyx/{$this->organization->uuid}/voice/";

        $this->telnyxPost('incoming')
            ->assertOk()
            ->assertSee('<Gather', false)
            ->assertSee('To reach Rabbi Test, press 1.')
            ->assertSee($prefix.'menu?attempt=1', false)
            // Telnyx has no actionOnEmptyResult, so silence falls through to a redirect with no digits.
            ->assertSee('<Redirect>'.url($prefix.'menu?attempt=1').'</Redirect>', false);

        $this->assertDatabaseHas('calls', ['call_sid' => 'v3:abc123', 'organization_id' => $this->organization->id]);
    }

    public function test_after_hours_emergency_key_falls_through_to_the_telnyx_url_when_nothing_is_pressed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-23 21:00', 'America/Los_Angeles'));
        $this->organization->update(['emergency_enabled' => true, 'emergency_phone' => '+15105550999']);
        $url = url("/telnyx/{$this->organization->uuid}/voice/after-hours-key");

        $this->telnyxPost('incoming')
            ->assertSee('<Gather', false)
            ->assertSee('<Redirect>'.$url.'</Redirect>', false);

        $this->telnyxPost('after-hours-key', ['Digits' => '9'])->assertSee('+15105550999');
    }

    public function test_pressing_a_key_forwards_the_call_with_the_announcement(): void
    {
        $this->telnyxPost('menu', ['Digits' => '1'], ['attempt' => 1])
            ->assertOk()
            ->assertSee('callerId="+14155550123"', false)
            ->assertSee('+15105550001</Number>', false)
            ->assertSee("/telnyx/{$this->organization->uuid}/voice/whisper", false);
    }

    public function test_voicemail_asks_telnyx_to_transcribe_when_turned_on(): void
    {
        $this->organization->update(['transcribe_voicemails' => true]);

        $this->telnyxPost('voicemail')
            ->assertSee('transcription="true"', false)
            ->assertSee('transcriptionCallback="'.e(route('voice.transcription', ['provider' => 'telnyx', 'organization' => $this->organization])).'"', false);
    }

    public function test_voicemail_records_one_channel(): void
    {
        $this->telnyxPost('voicemail')
            ->assertOk()
            ->assertSee('<Record', false)
            ->assertSee('channels="single"', false);
    }

    public function test_rejects_a_request_signed_with_another_key(): void
    {
        $body = http_build_query(['CallSid' => 'v3:abc123', 'From' => '+14155550123', 'To' => '+13415550100', 'AccountSid' => 'acct-1']);
        $otherKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());

        $this->telnyxPost('incoming', headers: $this->telnyxSignatureHeaders($body, secretKey: $otherKey))->assertForbidden();
        $this->telnyxPost('incoming', headers: [])->assertForbidden();
        $this->assertDatabaseCount('calls', 0);
    }

    public function test_rejects_an_old_signed_request(): void
    {
        $body = http_build_query(['CallSid' => 'v3:abc123', 'From' => '+14155550123', 'To' => '+13415550100', 'AccountSid' => 'acct-1']);

        $this->telnyxPost('incoming', headers: $this->telnyxSignatureHeaders($body, time() - 600))->assertForbidden();
    }

    public function test_the_provider_in_the_url_must_be_the_organizations_provider(): void
    {
        $this->post(route('voice.incoming', ['provider' => 'twilio', 'organization' => $this->organization]))->assertNotFound();

        $twilioOrganization = Organization::factory()->create();
        $url = route('voice.incoming', ['provider' => 'telnyx', 'organization' => $twilioOrganization]);
        $this->telnyxFormPost($url, ['CallSid' => 'v3:x'])->assertNotFound();
    }

    public function test_a_voicemail_is_copied_right_away_because_telnyx_links_expire(): void
    {
        Queue::fake([SyncVoicemailToCrm::class]);
        Storage::fake('local');
        Http::fake(['telephony-recorder-prod.s3.amazonaws.com/*' => Http::response('MP3DATA')]);
        $this->telnyxPost('incoming');

        $this->telnyxPost('recording', [
            'RecordingSid' => 'rec-1',
            'RecordingUrl' => 'https://telephony-recorder-prod.s3.amazonaws.com/abc/rec-1.mp3?X-Amz-Signature=x',
            'RecordingDuration' => '12',
            'RecordingStatus' => 'completed',
        ])->assertNoContent();

        $voicemail = Voicemail::sole();
        $this->assertSame("voicemails/{$this->organization->uuid}/{$voicemail->id}.mp3", $voicemail->audio_path);
        Storage::disk('local')->assertExists($voicemail->audio_path);

        // Played back from the copy, without asking Telnyx again.
        $user = User::factory()->create();
        $this->organization->users()->attach($user, ['role' => 'staff']);
        Http::fake(fn () => throw new \RuntimeException('No request expected.'));

        $this->actingAs($user)->get(route('voicemails.audio', $voicemail))->assertOk()->assertContent('MP3DATA');
    }

    public function test_record_by_phone_only_downloads_telnyx_recording_links(): void
    {
        Storage::fake('public');
        Http::fake(['telephony-recorder-prod.s3.amazonaws.com/*' => Http::response('MP3DATA')]);

        $this->telnyxPost('confirm', ['Digits' => '1'], ['slot' => 'greeting', 'recording' => 'https://evil.example.com/x.mp3'], routePrefix: 'record')
            ->assertStatus(422);

        $this->telnyxPost('confirm', ['Digits' => '1'], ['slot' => 'greeting', 'recording' => 'https://telephony-recorder-prod.s3.amazonaws.com/abc/rec-2.mp3'], routePrefix: 'record')
            ->assertOk()
            ->assertSee('Saved.');

        Storage::disk('public')->assertExists($this->organization->fresh()->greeting_audio);
    }
}
