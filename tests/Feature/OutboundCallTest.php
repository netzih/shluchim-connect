<?php

namespace Tests\Feature;

use App\Crm\ContactMatcher;
use App\Jobs\SyncCallToCrm;
use App\Models\Call;
use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;
use Twilio\Security\RequestValidator;

class OutboundCallTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $rabbi;

    private FakeTwilioHttpClient $twilio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->rabbi = User::factory()->create(['name' => 'Rabbi Test', 'phone' => '+15105550001']);
        $this->organization->users()->attach($this->rabbi, ['role' => 'owner']);

        $this->twilio = new FakeTwilioHttpClient(['/Calls.json' => ['sid' => 'CA-staff-leg']]);
        $this->app->instance(HttpClient::class, $this->twilio);
    }

    private function placeCall(string $to): TestResponse
    {
        Sanctum::actingAs($this->rabbi);

        return $this->postJson(route('api.v1.calls.store', ['organization' => $this->organization->slug]), ['to' => $to]);
    }

    /**
     * @param  array<string, string>  $params
     */
    private function twilioPost(string $step, Call $call, array $params = []): TestResponse
    {
        $url = route("outbound.{$step}", ['provider' => 'twilio', 'organization' => $this->organization, 'call' => $call]);
        $params = ['CallSid' => $call->call_sid, ...$params];
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    public function test_placing_a_call_rings_the_staff_member_from_the_organization_number(): void
    {
        $this->placeCall('(510) 555-0123')
            ->assertCreated()
            ->assertJsonPath('ringing', '(510) 555-0001');

        $request = $this->twilio->requests[0];
        $this->assertStringEndsWith('/Calls.json', $request['url']);
        $this->assertSame('+15105550001', $request['data']['To']);
        $this->assertSame('+13415550100', $request['data']['From']);

        $call = Call::sole();
        $this->assertSame('CA-staff-leg', $call->call_sid);
        $this->assertSame('outbound', $call->direction);
        $this->assertSame('+15105550123', $call->to);
        $this->assertSame($this->rabbi->id, $call->user_id);
        $this->assertSame('📞 Outgoing call', Conversation::where('phone', '+15105550123')->sole()->last_preview);
    }

    public function test_numbers_outside_the_us_and_canada_and_premium_numbers_are_refused(): void
    {
        $this->placeCall('+442071234567')->assertJsonValidationErrors('to');
        $this->placeCall('900-555-1234')->assertJsonValidationErrors('to');
        $this->placeCall('555-1234')->assertJsonValidationErrors('to');

        $this->assertSame([], $this->twilio->requests);
    }

    public function test_a_staff_member_without_a_phone_is_asked_for_one(): void
    {
        $this->rabbi->update(['phone' => null]);

        $this->placeCall('5105550123')->assertJsonValidationErrors('phone');

        $this->patchJson(route('api.v1.me.update'), ['phone' => '510-555-0002'])->assertJsonPath('phone', '+15105550002');
        $this->placeCall('5105550123')->assertCreated();
    }

    public function test_answering_asks_for_a_key_so_voicemail_cannot_connect_the_call(): void
    {
        $this->placeCall('5105550123');
        $call = Call::sole();

        $this->twilioPost('answer', $call)
            ->assertSee('<Gather', false)
            ->assertSee('Press 1 to call 5 1 0, 5 5 5, 0 1 2 3.')
            ->assertSee('<Hangup/>', false)
            ->assertDontSee('<Dial', false);
    }

    public function test_pressing_a_key_dials_the_person_showing_the_organization_number(): void
    {
        $this->placeCall('5105550123');
        $call = Call::sole();

        $this->twilioPost('connect', $call, ['Digits' => '1'])
            ->assertSee('callerId="+13415550100"', false)
            ->assertSee('<Number>+15105550123</Number>', false);

        $this->assertSame('dialing', $call->fresh()->outcome);
    }

    public function test_a_finished_call_is_recorded_and_sent_to_the_crm(): void
    {
        Queue::fake();
        $this->placeCall('5105550123');
        $call = Call::sole();
        $this->twilioPost('connect', $call, ['Digits' => '1']);

        $this->twilioPost('done', $call, ['DialCallStatus' => 'completed', 'DialCallDuration' => '192'])->assertSee('<Hangup/>', false);
        $this->twilioPost('status', $call, ['CallStatus' => 'completed']);

        $call->refresh();
        $this->assertSame('connected', $call->outcome);
        $this->assertSame(192, $call->duration);
        Queue::assertPushed(SyncCallToCrm::class);
    }

    public function test_a_staff_member_who_never_presses_a_key_is_noted_and_not_logged(): void
    {
        $this->placeCall('5105550123');
        $call = Call::sole();
        $this->twilioPost('answer', $call);

        $this->twilioPost('status', $call, ['CallStatus' => 'completed']);

        $this->assertSame('not-confirmed', $call->fresh()->outcome);
        $this->assertFalse($call->fresh()->reachedTheOtherPerson());
    }

    public function test_the_call_shows_in_the_conversation_timeline(): void
    {
        $this->placeCall('5105550123');
        $call = Call::sole();
        $call->update(['outcome' => 'connected', 'duration' => 65]);

        $this->getJson(route('api.v1.conversations.show', ['organization' => $this->organization->slug, 'conversation' => $call->conversation_id]))
            ->assertJsonPath('timeline.0.type', 'call')
            ->assertJsonPath('timeline.0.outcome', 'connected')
            ->assertJsonPath('timeline.0.placed_by', 'Rabbi Test');
    }

    public function test_the_crm_gets_an_outgoing_phone_call_activity_with_the_duration(): void
    {
        $this->organization->update(['crm_driver' => 'civicrm', 'crm_url' => 'https://crm.example.org', 'crm_api_key' => 'secret-key', 'crm_source_contact_id' => '1']);
        $conversation = Conversation::factory()->for($this->organization)->create(['phone' => '+15105550123', 'contact_name' => 'Moshe Cohen']);
        $call = Call::create([
            'organization_id' => $this->organization->id, 'conversation_id' => $conversation->id, 'call_sid' => 'CA9', 'direction' => 'outbound',
            'to' => '+15105550123', 'user_id' => $this->rabbi->id, 'outcome' => 'connected', 'duration' => 192,
        ]);
        Http::fake([
            '*Phone/get' => Http::response(['values' => [['contact_id' => 42, 'contact_id.display_name' => 'Moshe Cohen']]]),
            '*Activity/create' => Http::response(['values' => [['id' => 777]]]),
        ]);

        (new SyncCallToCrm($call))->handle(app(ContactMatcher::class));

        $this->assertSame('777', $call->fresh()->crm_activity_id);
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), 'Activity/create')) {
                return false;
            }
            $values = json_decode($request['params'], true)['values'];

            return $values['activity_type_id:name'] === 'Phone Call'
                && $values['subject'] === 'Outgoing call to Moshe Cohen (03:12)'
                && $values['duration'] === 4
                && $values['source_contact_id'] === 1
                && $values['target_contact_id'] === [42];
        });
    }
}
