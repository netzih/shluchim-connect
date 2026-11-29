<?php

namespace Tests\Feature;

use App\Jobs\SendAutomatedText;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Organization;
use App\Services\LineSchedule;
use App\Services\MessageSender;
use App\Services\MissedCallFollowUp;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;
use Twilio\Security\RequestValidator;

class MissedCallTextTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create([
            'name' => 'Chabad Test Center',
            'sms_active' => true,
            'sms_outbound_enabled' => true,
            'missed_call_text_enabled' => true,
        ]);
    }

    private function callEnds(string $callSid, array $attributes = [], string $from = '+14155550123'): TestResponse
    {
        Call::create(['organization_id' => $this->organization->id, 'call_sid' => $callSid, 'from' => $from, ...$attributes]);

        $url = route('voice.status', ['provider' => 'twilio', 'organization' => $this->organization]);
        $params = ['CallSid' => $callSid, 'CallStatus' => 'completed', 'CallDuration' => '25', 'From' => $from];
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    public function test_a_caller_who_left_a_voicemail_is_texted_back(): void
    {
        Queue::fake();

        $this->callEnds('CA1', ['outcome' => 'voicemail'])->assertNoContent();

        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->conversation->phone === '+14155550123'
            && str_contains($job->body, 'Sorry we missed your call to Chabad Test Center')
            && str_ends_with($job->body, 'Msg&data rates may apply. Reply STOP to opt out.')
            && $job->automation === MissedCallFollowUp::AUTOMATION);
        $this->assertNotNull(Call::where('call_sid', 'CA1')->sole()->texted_back_at);
    }

    public function test_the_organizations_own_wording_is_used(): void
    {
        Queue::fake();
        $this->organization->update(['missed_call_text' => 'We saw you called! Reply here.']);

        $this->callEnds('CA1', ['outcome' => 'after_hours']);

        Queue::assertPushed(SendAutomatedText::class, fn (SendAutomatedText $job): bool => $job->body === 'We saw you called! Reply here.');
    }

    public function test_answered_calls_are_not_texted(): void
    {
        Queue::fake();

        $this->callEnds('CA1', ['outcome' => 'answered', 'accepted' => true]);

        Queue::assertNothingPushed();
    }

    public function test_nothing_is_sent_when_turned_off_or_replies_are_off(): void
    {
        Queue::fake();

        $this->organization->update(['missed_call_text_enabled' => false]);
        $this->callEnds('CA1', ['outcome' => 'voicemail']);

        $this->organization->update(['missed_call_text_enabled' => true, 'sms_outbound_enabled' => false]);
        $this->callEnds('CA2', ['outcome' => 'voicemail']);

        Queue::assertNothingPushed();
    }

    public function test_a_caller_is_texted_at_most_once_a_day(): void
    {
        Queue::fake();

        $this->callEnds('CA1', ['outcome' => 'voicemail']);
        $this->callEnds('CA1-repeat-webhook', ['outcome' => 'voicemail']);
        $this->travel(25)->hours();
        $this->callEnds('CA2', ['outcome' => 'voicemail']);

        Queue::assertPushedTimes(SendAutomatedText::class, 2);
    }

    public function test_a_repeated_status_webhook_sends_one_text(): void
    {
        Queue::fake();
        $this->callEnds('CA1', ['outcome' => 'voicemail']);

        app(MissedCallFollowUp::class)->handle(Call::where('call_sid', 'CA1')->sole());

        Queue::assertPushedTimes(SendAutomatedText::class, 1);
    }

    public function test_people_who_replied_stop_and_numbers_outside_north_america_are_not_texted(): void
    {
        Queue::fake();
        Conversation::forPhone($this->organization, '+14155550123')->update(['opted_out_at' => now()]);

        $this->callEnds('CA1', ['outcome' => 'voicemail']);
        $this->callEnds('CA2', ['outcome' => 'voicemail'], from: '+442071234567');
        $this->callEnds('CA3', ['outcome' => 'voicemail'], from: 'anonymous');

        Queue::assertNothingPushed();
    }

    public function test_the_text_is_sent_and_labeled_as_automatic(): void
    {
        $fake = new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMauto1', 'status' => 'queued']]);
        $this->app->instance(HttpClient::class, $fake);
        $this->travelTo(CarbonImmutable::parse('2026-11-25 11:00', 'America/Los_Angeles')); // a Wednesday
        $conversation = Conversation::forPhone($this->organization, '+14155550123');

        (new SendAutomatedText($conversation, 'Sorry we missed you!', 'missed_call'))->handle(app(LineSchedule::class), app(MessageSender::class));

        $message = Message::sole();
        $this->assertSame('missed_call', $message->automation);
        $this->assertNull($message->sent_by_user_id);
        $this->assertSame('+14155550123', $fake->requests[0]['data']['To']);
    }

    public function test_on_shabbos_the_text_waits_until_after_havdalah(): void
    {
        $fake = new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMauto1', 'status' => 'queued']]);
        $this->app->instance(HttpClient::class, $fake);
        $this->travelTo(CarbonImmutable::parse('2026-11-28 12:00', 'America/Los_Angeles')); // Shabbos afternoon
        $conversation = Conversation::forPhone($this->organization, '+14155550123');

        $job = (new SendAutomatedText($conversation, 'Sorry we missed you!', 'missed_call'));
        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(SendAutomatedText::SHABBOS_RECHECK_SECONDS);
        $queueJob->shouldReceive('isReleased', 'isDeletedOrReleased', 'hasFailed')->andReturnFalse();
        $job->setJob($queueJob);

        $job->handle(app(LineSchedule::class), app(MessageSender::class));

        $this->assertSame(0, Message::count());
        $this->assertSame([], $fake->requests);
    }

    public function test_texts_that_were_waiting_are_dropped_if_the_person_opted_out_meanwhile(): void
    {
        $fake = new FakeTwilioHttpClient(['Messages.json' => ['sid' => 'SMauto1', 'status' => 'queued']]);
        $this->app->instance(HttpClient::class, $fake);
        $this->travelTo(CarbonImmutable::parse('2026-11-25 11:00', 'America/Los_Angeles'));
        $conversation = Conversation::forPhone($this->organization, '+14155550123');
        $job = new SendAutomatedText($conversation, 'Sorry we missed you!', 'missed_call');
        $conversation->update(['opted_out_at' => now()]);

        $job->handle(app(LineSchedule::class), app(MessageSender::class));

        $this->assertSame(0, Message::count());
    }
}
