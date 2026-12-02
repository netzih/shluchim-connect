<?php

namespace Tests\Feature;

use App\Jobs\EmailVoicemailAlert;
use App\Jobs\SendPushAlert;
use App\Jobs\SyncVoicemailToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\Voicemail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class VoiceFlowTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Extension $rabbi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create(['name' => 'Chabad Test Center']);
        $this->rabbi = Extension::factory()->for($this->organization)->create(['digit' => 1, 'name' => 'Rabbi Test', 'phone' => '+15105550001']);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $query
     */
    private function twilioPost(string $step, array $params = [], array $query = [], ?string $token = null): TestResponse
    {
        $url = route("voice.{$step}", ['provider' => 'twilio', 'organization' => $this->organization, ...$query]);
        $params = ['CallSid' => 'CA123', 'From' => '+14155550123', 'To' => '+13415550100', ...$params];
        $signature = (new RequestValidator($token ?? 'test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    private function at(string $localTime): void
    {
        $this->travelTo(CarbonImmutable::parse($localTime, 'America/Los_Angeles'));
    }

    public function test_rejects_requests_with_a_bad_signature(): void
    {
        $this->twilioPost('incoming', token: 'wrong-token')->assertForbidden();
    }

    public function test_calls_from_a_blocked_number_are_turned_away_without_logging(): void
    {
        $this->at('2026-11-23 10:00');
        Conversation::factory()->for($this->organization)->create(['phone' => '+14155550123'])->block();

        $this->twilioPost('incoming')
            ->assertSee('<Reject reason="busy"/>', false)
            ->assertDontSee('<Gather', false);

        $this->assertDatabaseCount('calls', 0);
    }

    public function test_plays_the_menu_during_office_hours(): void
    {
        $this->at('2026-11-23 10:00'); // Monday

        $this->twilioPost('incoming')
            ->assertOk()
            ->assertSee('<Gather', false)
            ->assertSee('Thank you for calling Chabad Test Center.')
            ->assertSee('To reach Rabbi Test, press 1.')
            ->assertSee('To leave a message, press 0.');

        $this->assertDatabaseHas('calls', ['call_sid' => 'CA123', 'from' => '+14155550123']);
    }

    public function test_disabled_extensions_are_left_out_of_the_menu(): void
    {
        $this->at('2026-11-23 10:00');
        Extension::factory()->for($this->organization)->create(['digit' => 2, 'name' => 'Mrs. Test', 'enabled' => false]);

        $this->twilioPost('incoming')->assertDontSee('Mrs. Test');
    }

    public function test_sends_callers_to_voicemail_after_hours(): void
    {
        $this->at('2026-11-23 19:30');

        $this->twilioPost('incoming')
            ->assertSee('Our office is currently closed.')
            ->assertSee('/voice/voicemail', false)
            ->assertDontSee('<Gather', false);

        $this->assertSame('after_hours', Call::first()->outcome);
    }

    private function withEmergencyLine(array $settings = []): void
    {
        $this->organization->update(['emergency_enabled' => true, 'emergency_phone' => '+15105550999', ...$settings]);
    }

    public function test_after_hours_offers_the_emergency_key_when_it_is_on(): void
    {
        $this->at('2026-11-23 19:30');
        $this->withEmergencyLine();

        $this->twilioPost('incoming')
            ->assertSee('<Gather', false)
            ->assertSee('Our office is currently closed.')
            ->assertSee('If this is an emergency, press 9. Otherwise, stay on the line to leave a message.')
            ->assertSee('/voice/after-hours-key', false)
            ->assertDontSee('To reach Rabbi Test');

        $this->assertSame('after_hours', Call::first()->outcome);
    }

    public function test_the_emergency_line_needs_a_number(): void
    {
        $this->at('2026-11-23 19:30');
        $this->organization->update(['emergency_enabled' => true, 'emergency_phone' => null]);

        $this->twilioPost('incoming')->assertDontSee('<Gather', false)->assertSee('/voice/voicemail', false);
        $this->twilioPost('after-hours-key', ['Digits' => '9'])->assertSee('/voice/voicemail', false)->assertDontSee('<Dial', false);
    }

    public function test_pressing_the_emergency_key_rings_the_emergency_number(): void
    {
        $this->withEmergencyLine(['emergency_digit' => 5]);

        $this->twilioPost('after-hours-key', ['Digits' => '5'])
            ->assertSee('<Dial', false)
            ->assertSee('+15105550999')
            ->assertSee('callerId="+14155550123"', false)
            ->assertSee('emergency=1', false)
            ->assertSee('/voice/dial-done', false);

        $this->assertSame('emergency', Call::first()->outcome);
    }

    public function test_other_keys_or_silence_after_hours_go_to_voicemail(): void
    {
        $this->withEmergencyLine();

        $this->twilioPost('after-hours-key', ['Digits' => '1'])->assertSee('/voice/voicemail', false)->assertDontSee('<Dial', false);
        $this->twilioPost('after-hours-key', ['Digits' => ''])->assertSee('/voice/voicemail', false)->assertDontSee('<Dial', false);
    }

    public function test_the_emergency_announcement_says_it_is_an_emergency(): void
    {
        $this->organization->update(['whisper_message' => 'Shul call, press 1.']);

        $this->twilioPost('whisper', [], ['call' => 1, 'emergency' => 1])->assertSee('Emergency call for Chabad Test Center. Press 1 to accept.');
        $this->twilioPost('whisper', [], ['call' => 1])->assertSee('Shul call, press 1.');
    }

    public function test_an_unanswered_emergency_goes_to_voicemail_and_stays_marked(): void
    {
        $this->withEmergencyLine();
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'outcome' => 'emergency']);

        $this->twilioPost('dial-done', ['DialCallStatus' => 'no-answer'])->assertSee('/voice/voicemail', false);
        $this->twilioPost('voicemail')->assertSee('<Record', false);

        $this->assertSame('emergency', Call::first()->outcome);
    }

    public function test_the_emergency_key_is_not_offered_on_shabbos(): void
    {
        $this->at('2026-11-28 12:00');
        $this->withEmergencyLine();

        $this->twilioPost('incoming')->assertDontSee('emergency')->assertSee('<Hangup', false);
    }

    public function test_office_hours_include_sunday(): void
    {
        $this->at('2026-11-22 12:00'); // Sunday

        $this->twilioPost('incoming')->assertSee('<Gather', false);
    }

    public function test_plays_the_shabbos_message_and_hangs_up_on_shabbos(): void
    {
        $this->at('2026-11-28 12:00'); // Saturday

        $this->twilioPost('incoming')
            ->assertSee('Please call back after Shabbat.')
            ->assertSee('<Hangup/>', false)
            ->assertDontSee('/voice/voicemail', false);

        $this->assertSame('shabbos', Call::first()->outcome);
    }

    public function test_shabbos_starts_at_candle_lighting_on_friday(): void
    {
        // Richmond, CA sunset on 2026-11-27 is about 4:52 pm, so candle lighting is about 4:34 pm.
        $this->at('2026-11-27 16:15');
        $this->twilioPost('incoming')->assertSee('<Gather', false);

        $this->at('2026-11-27 16:45');
        $this->twilioPost('incoming', ['CallSid' => 'CA456'])->assertSee('Please call back after Shabbat.');
    }

    public function test_shabbos_ends_after_havdalah_on_saturday_night(): void
    {
        $this->at('2026-11-28 17:10');
        $this->twilioPost('incoming')->assertSee('Please call back after Shabbat.');

        $this->at('2026-11-28 18:00');
        $this->twilioPost('incoming', ['CallSid' => 'CA456'])->assertSee('<Gather', false);
    }

    public function test_yom_tov_is_treated_like_shabbos(): void
    {
        $this->at('2027-04-22 12:00'); // First day of Pesach 5787, a Thursday

        $this->twilioPost('incoming')->assertSee('Please call back after Shabbat.');
    }

    public function test_shabbos_mode_can_be_turned_off(): void
    {
        $this->organization->update(['shabbos_mode' => false, 'office_hours' => array_fill_keys(['1', '2', '3', '4', '5', '6', '7'], ['09:00', '19:00'])]);
        $this->at('2026-11-28 12:00');

        $this->twilioPost('incoming')->assertSee('<Gather', false);
    }

    public function test_pressing_an_extension_forwards_with_a_whisper_and_the_callers_number(): void
    {
        $this->at('2026-11-23 10:00');

        $this->twilioPost('menu', ['Digits' => '1'])
            ->assertSee('<Dial', false)
            ->assertSee('callerId="+14155550123"', false)
            ->assertSee('+15105550001')
            ->assertSee('/voice/whisper', false);

        $this->assertSame($this->rabbi->id, Call::first()->extension_id);
    }

    public function test_a_ring_group_rings_every_phone_at_once_each_with_the_whisper(): void
    {
        $this->at('2026-11-23 10:00');
        $this->rabbi->update(['also_ring' => ['+15105550002', '+15105550003']]);

        $response = $this->twilioPost('menu', ['Digits' => '1'])->assertSee('<Dial', false);

        $this->assertSame(3, substr_count($response->getContent(), '<Number'));
        $this->assertSame(3, substr_count($response->getContent(), '/voice/whisper'));
        $response->assertSee('+15105550001')->assertSee('+15105550002')->assertSee('+15105550003');
    }

    public function test_caller_id_can_show_the_organization_number(): void
    {
        $this->organization->update(['caller_id_mode' => 'org']);

        $this->twilioPost('menu', ['Digits' => '1'])->assertSee('callerId="+13415550100"', false);
    }

    public function test_blocked_caller_ids_fall_back_to_the_organization_number(): void
    {
        $this->twilioPost('menu', ['Digits' => '1', 'From' => 'anonymous'])->assertSee('callerId="+13415550100"', false);
    }

    public function test_pressing_zero_goes_to_voicemail(): void
    {
        $this->twilioPost('menu', ['Digits' => '0'])->assertSee('/voice/voicemail', false);
    }

    public function test_menu_and_voicemail_keys_follow_the_settings(): void
    {
        $this->at('2026-11-23 10:00');
        $this->organization->update(['voicemail_digit' => 7]);
        $this->rabbi->update(['digit' => 2]);

        $this->twilioPost('incoming')
            ->assertSee('To reach Rabbi Test, press 2.')
            ->assertSee('To leave a message, press 7.');

        $this->twilioPost('menu', ['Digits' => '7'])->assertSee('/voice/voicemail', false);
        $this->twilioPost('menu', ['Digits' => '0'])->assertSee('not a valid option');
        $this->twilioPost('menu', ['Digits' => '1'])->assertSee('not a valid option');
        $this->twilioPost('menu', ['Digits' => '2'])->assertSee('+15105550001');
    }

    public function test_no_input_repeats_the_menu_once_then_goes_to_voicemail(): void
    {
        $this->twilioPost('menu', ['Digits' => ''], ['attempt' => 1])
            ->assertSee('<Gather', false)
            ->assertDontSee('Thank you for calling');

        $this->twilioPost('menu', ['Digits' => ''], ['attempt' => 2])
            ->assertSee('/voice/voicemail', false);
    }

    public function test_accepting_the_whisper_bridges_the_call(): void
    {
        $call = Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123']);

        $this->twilioPost('whisper-accept', ['CallSid' => 'CA-child', 'Digits' => '1'], ['call' => $call->id])
            ->assertDontSee('<Hangup', false);

        $this->assertTrue($call->fresh()->accepted);
    }

    public function test_an_unanswered_forward_goes_to_that_persons_voicemail(): void
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123']);

        $this->twilioPost('dial-done', ['DialCallStatus' => 'completed'], ['extension' => $this->rabbi->id])
            ->assertSee('/voice/voicemail', false)
            ->assertSee('extension='.$this->rabbi->id, false);
    }

    public function test_an_accepted_forward_hangs_up_when_done(): void
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'accepted' => true]);

        $this->twilioPost('dial-done', ['DialCallStatus' => 'completed'], ['extension' => $this->rabbi->id])
            ->assertSee('<Hangup/>', false);
    }

    public function test_voicemail_prompt_names_the_person(): void
    {
        $this->twilioPost('voicemail', [], ['extension' => $this->rabbi->id])
            ->assertSee('Rabbi Test is not available.')
            ->assertSee('<Record', false)
            ->assertDontSee('transcribe', false);
    }

    public function test_finished_recordings_are_saved_once(): void
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'from' => '+14155550123']);
        $params = ['RecordingSid' => 'RE1', 'RecordingUrl' => 'https://api.twilio.com/rec/RE1', 'RecordingDuration' => '12', 'RecordingStatus' => 'completed'];

        $this->twilioPost('recording', $params, ['extension' => $this->rabbi->id])->assertNoContent();
        $this->twilioPost('recording', $params, ['extension' => $this->rabbi->id])->assertNoContent();

        $this->assertSame(1, Voicemail::count());
        $this->assertDatabaseHas('voicemails', ['recording_sid' => 'RE1', 'extension_id' => $this->rabbi->id, 'from' => '+14155550123']);
    }

    public function test_an_unanswered_emergency_leaves_a_message_in_the_emergency_mailbox(): void
    {
        $this->withEmergencyLine();
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'from' => '+14155550123', 'outcome' => 'emergency']);

        $this->twilioPost('voicemail')->assertSee('we could not reach anyone right now');
        $this->twilioPost('recording', ['RecordingSid' => 'RE9', 'RecordingUrl' => 'https://api.twilio.com/rec/RE9', 'RecordingDuration' => '8', 'RecordingStatus' => 'completed'])
            ->assertNoContent();

        $voicemail = Voicemail::sole();
        $this->assertTrue($voicemail->emergency);
        $this->assertSame('Emergency', $voicemail->mailboxName());
    }

    public function test_ordinary_voicemails_are_not_in_the_emergency_mailbox(): void
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => 'CA123', 'from' => '+14155550123', 'outcome' => 'after_hours']);

        $this->twilioPost('voicemail')->assertDontSee('could not reach anyone');
        $this->twilioPost('recording', ['RecordingSid' => 'RE8', 'RecordingUrl' => 'https://api.twilio.com/rec/RE8', 'RecordingDuration' => '8', 'RecordingStatus' => 'completed']);

        $voicemail = Voicemail::sole();
        $this->assertFalse($voicemail->emergency);
        $this->assertNull($voicemail->mailboxName());
    }

    public function test_very_short_recordings_are_ignored(): void
    {
        $this->twilioPost('recording', ['RecordingSid' => 'RE2', 'RecordingUrl' => 'https://x', 'RecordingDuration' => '1'])->assertNoContent();

        $this->assertSame(0, Voicemail::count());
    }

    public function test_voicemail_asks_twilio_to_transcribe_when_turned_on(): void
    {
        $this->organization->update(['transcribe_voicemails' => true]);

        $this->twilioPost('voicemail')
            ->assertSee('transcribe="true"', false)
            ->assertSee('transcribeCallback="'.e(route('voice.transcription', ['provider' => 'twilio', 'organization' => $this->organization])).'"', false);
    }

    public function test_a_transcript_is_saved_and_the_alert_is_updated_with_it(): void
    {
        Bus::fake([SendPushAlert::class]);
        $voicemail = $this->recordVoicemail('RE5', duration: 20);

        $this->twilioPost('transcription', ['RecordingSid' => 'RE5', 'TranscriptionStatus' => 'completed', 'TranscriptionText' => 'Please call me back about the bris.'])
            ->assertNoContent();

        $this->assertSame('Please call me back about the bris.', $voicemail->fresh()->transcript);
        Bus::assertDispatchedAfterResponse(SendPushAlert::class, fn (SendPushAlert $alert): bool => str_contains($alert->alert['body'], 'about the bris')
            && $alert->alert['tag'] === "voicemail-{$voicemail->id}");
    }

    public function test_a_transcript_that_arrives_before_the_recording_is_kept(): void
    {
        $this->twilioPost('transcription', ['RecordingSid' => 'RE6', 'TranscriptionStatus' => 'completed', 'TranscriptionText' => 'Mazel tov!'])
            ->assertNoContent();

        $this->assertSame('Mazel tov!', $this->recordVoicemail('RE6', duration: 5)->transcript);
    }

    public function test_failed_transcriptions_are_ignored(): void
    {
        $voicemail = $this->recordVoicemail('RE7', duration: 5);

        $this->twilioPost('transcription', ['RecordingSid' => 'RE7', 'TranscriptionStatus' => 'failed', 'TranscriptionText' => ''])
            ->assertNoContent();

        $this->assertNull($voicemail->fresh()->transcript);
    }

    public function test_the_crm_note_waits_for_the_transcript_only_when_transcription_is_on(): void
    {
        Queue::fake([SyncVoicemailToCrm::class]);
        $this->organization->update(['transcribe_voicemails' => true]);

        $this->recordVoicemail('RE10', duration: 30);
        $this->recordVoicemail('RE11', duration: 150); // too long for Twilio to transcribe

        Queue::assertPushed(SyncVoicemailToCrm::class, fn (SyncVoicemailToCrm $job): bool => $job->voicemail->recording_sid === 'RE10' && $job->delay !== null);
        Queue::assertPushed(SyncVoicemailToCrm::class, fn (SyncVoicemailToCrm $job): bool => $job->voicemail->recording_sid === 'RE11' && $job->delay === null);
    }

    private function recordVoicemail(string $recordingSid, int $duration): Voicemail
    {
        Call::firstOrCreate(['organization_id' => $this->organization->id, 'call_sid' => 'CA123'], ['from' => '+14155550123']);

        $this->twilioPost('recording', [
            'RecordingSid' => $recordingSid,
            'RecordingUrl' => "https://api.twilio.com/rec/{$recordingSid}",
            'RecordingDuration' => (string) $duration,
            'RecordingStatus' => 'completed',
        ])->assertNoContent();

        return Voicemail::where('recording_sid', $recordingSid)->sole();
    }

    public function test_voicemail_emails_wait_for_the_transcript_except_emergencies(): void
    {
        Queue::fake([EmailVoicemailAlert::class]);
        $this->organization->update(['transcribe_voicemails' => true]);

        $this->recordVoicemail('RE20', duration: 30);
        Call::where('call_sid', 'CA123')->update(['outcome' => 'emergency']);
        $this->recordVoicemail('RE21', duration: 30);

        Queue::assertPushed(EmailVoicemailAlert::class, fn (EmailVoicemailAlert $job): bool => $job->voicemail->recording_sid === 'RE20' && $job->delay !== null);
        Queue::assertPushed(EmailVoicemailAlert::class, fn (EmailVoicemailAlert $job): bool => $job->voicemail->recording_sid === 'RE21' && $job->delay === null);
    }

    public function test_an_arriving_transcript_sends_the_voicemail_email(): void
    {
        Queue::fake([EmailVoicemailAlert::class]);
        $this->recordVoicemail('RE22', duration: 30);

        $this->twilioPost('transcription', ['RecordingSid' => 'RE22', 'TranscriptionStatus' => 'completed', 'TranscriptionText' => 'Hello']);

        Queue::assertPushedTimes(EmailVoicemailAlert::class, 2);
    }
}
