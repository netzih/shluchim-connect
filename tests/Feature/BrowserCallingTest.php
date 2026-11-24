<?php

namespace Tests\Feature;

use App\Jobs\SyncCallToCrm;
use App\Models\Call;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;
use Twilio\Security\RequestValidator;

class BrowserCallingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $rabbi;

    private FakeTwilioHttpClient $twilio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->rabbi = User::factory()->create();
        $this->organization->users()->attach($this->rabbi, ['role' => 'owner']);

        $this->twilio = new FakeTwilioHttpClient([
            '/Keys.json' => ['sid' => 'SK123', 'secret' => 'key-secret'],
            '/Applications.json' => ['sid' => 'AP123'],
        ]);
        $this->app->instance(HttpClient::class, $this->twilio);
    }

    /**
     * @param  array<string, string>  $params
     */
    private function twilioPost(string $step, array $params): TestResponse
    {
        $url = route("browser.{$step}", ['provider' => 'twilio', 'organization' => $this->organization]);
        $signature = (new RequestValidator('test-auth-token'))->computeSignature($url, $params);

        return $this->post($url, $params, ['X-Twilio-Signature' => $signature]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJwt(string $jwt): array
    {
        return json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true);
    }

    public function test_the_first_token_sets_up_twilio_once_and_grants_outgoing_calls_only(): void
    {
        Sanctum::actingAs($this->rabbi);
        $url = route('api.v1.voice-token', ['organization' => $this->organization->slug]);

        $token = $this->postJson($url)->assertOk()->json('token');
        $this->postJson($url)->assertOk();

        $this->assertCount(2, $this->twilio->requests); // one key, one TwiML app, then reused
        $app = collect($this->twilio->requests)->first(fn (array $r): bool => str_ends_with($r['url'], '/Applications.json'));
        $this->assertSame(route('browser.connect', ['provider' => 'twilio', 'organization' => $this->organization]), $app['data']['VoiceUrl']);

        $claims = $this->decodeJwt($token);
        $this->assertSame('SK123', $claims['iss']);
        $this->assertSame('user-'.$this->rabbi->id, $claims['grants']['identity']);
        $this->assertSame('AP123', $claims['grants']['voice']['outgoing']['application_sid']);
        $this->assertFalse($claims['grants']['voice']['incoming']['allow'] ?? false);

        $this->organization->refresh();
        $this->assertSame('key-secret', $this->organization->twilio_api_key_secret);
        $this->assertNotSame('key-secret', $this->organization->getRawOriginal('twilio_api_key_secret'));
    }

    public function test_switching_twilio_accounts_clears_the_in_app_calling_setup(): void
    {
        $this->organization->update(['twilio_api_key_sid' => 'SK1', 'twilio_api_key_secret' => 's', 'twilio_twiml_app_sid' => 'AP1']);

        $this->organization->update(['twilio_account_sid' => 'AC'.str_repeat('9', 32)]);

        $this->assertNull($this->organization->fresh()->twilio_twiml_app_sid);
    }

    public function test_a_call_from_the_app_dials_the_person_as_the_organization(): void
    {
        $this->twilioPost('connect', ['CallSid' => 'CA-app', 'From' => 'client:user-'.$this->rabbi->id, 'To' => '(510) 555-0123'])
            ->assertSee('callerId="+13415550100"', false)
            ->assertSee('answerOnBridge="true"', false)
            ->assertSee('<Number>+15105550123</Number>', false);

        $call = Call::sole();
        $this->assertSame('outbound', $call->direction);
        $this->assertSame($this->rabbi->id, $call->user_id);
        $this->assertSame('dialing', $call->outcome);
    }

    public function test_only_members_can_call_and_only_us_and_canadian_numbers(): void
    {
        $stranger = User::factory()->create();

        $this->twilioPost('connect', ['CallSid' => 'CA1', 'From' => 'client:user-'.$stranger->id, 'To' => '5105550123'])
            ->assertSee('<Hangup/>', false)
            ->assertDontSee('<Dial', false);

        $this->twilioPost('connect', ['CallSid' => 'CA2', 'From' => 'client:user-'.$this->rabbi->id, 'To' => '+442071234567'])
            ->assertSee('Only United States and Canadian numbers')
            ->assertDontSee('<Dial', false);

        $this->assertSame(0, Call::count());
    }

    public function test_hanging_up_before_they_answer_is_recorded(): void
    {
        Queue::fake();
        $this->twilioPost('connect', ['CallSid' => 'CA-app', 'From' => 'client:user-'.$this->rabbi->id, 'To' => '5105550123']);

        $this->twilioPost('status', ['CallSid' => 'CA-app', 'CallStatus' => 'completed']);

        $this->assertSame('canceled', Call::sole()->outcome);
        Queue::assertPushed(SyncCallToCrm::class);
    }
}
