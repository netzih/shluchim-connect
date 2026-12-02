<?php

namespace Tests\Feature;

use App\Models\Extension;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Twilio\Security\RequestValidator;

class GreetingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create(['name' => 'Chabad Test Center']);
        Extension::factory()->for($this->organization)->create(['digit' => 2, 'name' => 'Rabbi Test']);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'America/Los_Angeles'));
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, mixed>  $query
     */
    private function twilioPost(string $route, array $params = [], array $query = []): TestResponse
    {
        $url = route($route, ['provider' => 'twilio', 'organization' => $this->organization, ...$query]);
        $params = ['CallSid' => 'CA1', 'From' => '+14155550123', ...$params];
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    public function test_a_custom_greeting_is_followed_by_the_options_by_default(): void
    {
        $this->organization->update(['greeting' => 'Welcome to Chabad.']);

        $this->twilioPost('voice.incoming')
            ->assertSee('Welcome to Chabad.')
            ->assertSee('To reach Rabbi Test, press 2.')
            ->assertDontSee('Thank you for calling');
    }

    public function test_a_greeting_that_lists_the_options_plays_alone(): void
    {
        $this->organization->update(['greeting' => 'Welcome. For the Rabbi press 2.', 'menu_reads_options' => false]);

        $this->twilioPost('voice.incoming')
            ->assertSee('Welcome. For the Rabbi press 2.')
            ->assertDontSee('To reach Rabbi Test');

        // The greeting is the menu, so it repeats when the caller presses nothing.
        $this->twilioPost('voice.menu', ['Digits' => ''], ['attempt' => 1])
            ->assertSee('Welcome. For the Rabbi press 2.');
    }

    public function test_turning_off_options_without_a_custom_greeting_still_reads_them(): void
    {
        $this->organization->update(['menu_reads_options' => false]);

        $this->twilioPost('voice.incoming')->assertSee('To reach Rabbi Test, press 2.');
    }

    public function test_a_recorded_greeting_is_played_instead_of_read(): void
    {
        $this->organization->update(['greeting_audio' => 'audio/x/greeting.mp3', 'menu_reads_options' => false]);

        $this->twilioPost('voice.incoming')
            ->assertSee('<Play>', false)
            ->assertSee('/storage/audio/x/greeting.mp3', false)
            ->assertDontSee('Thank you for calling');
    }

    public function test_recorded_shabbos_message_plays_on_shabbos(): void
    {
        $this->organization->update(['shabbos_audio' => 'audio/x/shabbos.mp3']);
        $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00', 'America/Los_Angeles'));

        $this->twilioPost('voice.incoming')->assertSee('/storage/audio/x/shabbos.mp3', false)->assertSee('<Hangup/>', false);
    }

    public function test_record_by_phone_records_plays_back_and_saves(): void
    {
        Storage::fake('public');
        Http::fake(['api.twilio.com/*' => Http::response('MP3DATA')]);

        $this->twilioPost('record.start', [], ['slot' => 'greeting'])->assertSee('<Record', false);

        $this->twilioPost('record.done', ['RecordingUrl' => 'https://api.twilio.com/rec/RE1', 'RecordingDuration' => '6'], ['slot' => 'greeting'])
            ->assertSee('<Play>https://api.twilio.com/rec/RE1</Play>', false)
            ->assertSee('press 1', false);

        $this->twilioPost('record.confirm', ['Digits' => '1'], ['slot' => 'greeting', 'recording' => 'https://api.twilio.com/rec/RE1'])
            ->assertSee('Saved.');

        $path = $this->organization->fresh()->greeting_audio;
        $this->assertNotNull($path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame('MP3DATA', Storage::disk('public')->get($path));
    }

    public function test_record_again_and_rejecting_foreign_urls(): void
    {
        $this->twilioPost('record.confirm', ['Digits' => '2'], ['slot' => 'shabbos', 'recording' => 'https://api.twilio.com/rec/RE1'])
            ->assertSee('/record/shabbos/start', false);

        $this->twilioPost('record.confirm', ['Digits' => '1'], ['slot' => 'shabbos', 'recording' => 'https://evil.example.com/x'])
            ->assertStatus(422);

        $this->twilioPost('record.start', [], ['slot' => 'nonsense'])->assertNotFound();
    }

    public function test_a_preview_call_plays_the_menu_without_logging_a_call(): void
    {
        $this->organization->update(['greeting' => 'Welcome to the Chabad House.']);

        $this->twilioPost('voice.preview')
            ->assertSee('Here is what callers hear during office hours.')
            ->assertSee('Welcome to the Chabad House.')
            ->assertSee('To reach Rabbi Test, press 2.')
            ->assertDontSee('<Gather', false)
            ->assertSee('<Hangup/>', false);

        $this->assertDatabaseCount('calls', 0);
    }

    public function test_a_preview_call_can_play_the_after_hours_or_shabbos_message(): void
    {
        $this->twilioPost('voice.preview', [], ['as' => 'after_hours'])
            ->assertSee('Here is what callers hear after hours.')
            ->assertSee('Our office is currently closed.')
            ->assertSee('Please leave a message after the tone.');

        $this->twilioPost('voice.preview', [], ['as' => 'shabbos'])
            ->assertSee('In honor of Shabbat');
    }
}
