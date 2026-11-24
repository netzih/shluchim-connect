<?php

namespace Tests\Feature;

use App\Filament\Pages\Tenancy\EditOrganization;
use App\Models\Call;
use App\Models\Organization;
use App\Models\User;
use App\Telephony\TelnyxProvider;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Tests\Support\SignsTelnyxWebhooks;
use Tests\TestCase;

/**
 * What the app asks of an organization's Telnyx account through the v2 API.
 */
class TelnyxProviderTest extends TestCase
{
    use RefreshDatabase;
    use SignsTelnyxWebhooks;

    private const API = 'https://api.telnyx.com/v2/';

    private Organization $organization;

    private User $rabbi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTelnyxKeys();
        $this->organization = Organization::factory()->telnyx($this->telnyxPublicKey)->create();
        $this->rabbi = User::factory()->create(['phone' => '+15105550001']);
        $this->organization->users()->attach($this->rabbi, ['role' => 'owner']);

        Http::preventStrayRequests();
        Http::fake([
            self::API.'balance' => Http::response(['data' => ['balance' => '20.00', 'currency' => 'USD']]),
            self::API.'phone_numbers?*' => Http::response(['data' => [
                ['id' => '1293384261075731499', 'phone_number' => '+13415550100', 'customer_reference' => 'Main line'],
                ['id' => '1293384261075731500', 'phone_number' => '+13415550101', 'customer_reference' => null],
            ]]),
            self::API.'phone_numbers/1293384261075731500' => Http::response(['data' => ['id' => '1293384261075731500', 'phone_number' => '+13415550101']]),
            self::API.'phone_numbers/*' => Http::response(['data' => []]),
            self::API.'outbound_voice_profiles' => Http::response(['data' => ['id' => 'ovp-1']]),
            self::API.'texml_applications' => Http::response(['data' => ['id' => 'texml-1']]),
            self::API.'messaging_profiles' => Http::response(['data' => ['id' => 'mp-1']]),
            self::API.'credential_connections' => Http::response(['data' => ['id' => 'cc-1']]),
            self::API.'telephony_credentials' => Http::response(['data' => ['id' => 'cred-1', 'sip_username' => 'gencredAbC123']]),
            self::API.'telephony_credentials/cred-1/token' => Http::response('eyJ.jwt.token', 201, ['Content-Type' => 'text/plain']),
            self::API.'texml/calls/texml-1' => Http::response(['call_sid' => 'v3:out-1', 'status' => 'queued']),
        ]);
    }

    private function provider(): TelnyxProvider
    {
        return new TelnyxProvider($this->organization);
    }

    /**
     * @return list<Request>
     */
    private function requestsTo(string $path, string $method = 'POST'): array
    {
        return Http::recorded(fn (Request $request): bool => $request->method() === $method && $request->url() === self::API.$path)
            ->map(fn (array $pair): Request => $pair[0])
            ->values()
            ->all();
    }

    public function test_lists_the_accounts_numbers_with_their_names(): void
    {
        $this->assertSame([
            '1293384261075731499' => '(341) 555-0100 — Main line',
            '1293384261075731500' => '(341) 555-0101',
        ], $this->provider()->voiceNumbers());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer KEYtest'));
    }

    public function test_turning_on_the_menu_sets_up_telnyx_once_and_points_the_number_at_it(): void
    {
        $this->provider()->activateVoice();
        $this->organization->update(['voice_active' => false]);
        $this->provider()->activateVoice();

        $this->assertCount(1, $this->requestsTo('outbound_voice_profiles'));
        $profile = $this->requestsTo('outbound_voice_profiles')[0];
        $this->assertSame(['US', 'CA'], $profile['whitelisted_destinations']);

        $this->assertCount(1, $this->requestsTo('texml_applications'));
        $app = $this->requestsTo('texml_applications')[0];
        $this->assertSame(url("/telnyx/{$this->organization->uuid}/voice/incoming"), $app['voice_url']);
        $this->assertSame('ovp-1', $app['outbound']['outbound_voice_profile_id']);

        $patch = $this->requestsTo('phone_numbers/1293384261075731499', 'PATCH')[0];
        $this->assertSame('texml-1', $patch['connection_id']);

        $organization = $this->organization->fresh();
        $this->assertTrue($organization->voice_active);
        $this->assertSame('texml-1', $organization->telnyx_texml_app_id);
    }

    public function test_turning_on_texting_creates_a_messaging_profile_for_the_number(): void
    {
        $this->provider()->activateSms();

        $profile = $this->requestsTo('messaging_profiles')[0];
        $this->assertSame(route('messaging', ['provider' => 'telnyx', 'organization' => $this->organization]), $profile['webhook_url']);
        $this->assertSame('mp-1', $this->requestsTo('phone_numbers/1293384261075731499/messaging', 'PATCH')[0]['messaging_profile_id']);
        $this->assertTrue($this->organization->fresh()->sms_active);
    }

    public function test_ring_my_phone_places_a_texml_call_from_the_organization_number(): void
    {
        Sanctum::actingAs($this->rabbi);

        $this->postJson(route('api.v1.calls.store', ['organization' => $this->organization->slug]), ['to' => '(510) 555-0123'])->assertCreated();

        $call = Call::sole();
        $this->assertSame('v3:out-1', $call->call_sid);
        $request = $this->requestsTo('texml/calls/texml-1')[0];
        $this->assertSame('+15105550001', $request['To']);
        $this->assertSame('+13415550100', $request['From']);
        $this->assertSame(route('outbound.answer', ['provider' => 'telnyx', 'organization' => $this->organization, 'call' => $call]), $request['Url']);
    }

    public function test_in_app_calling_gives_each_person_their_own_credential(): void
    {
        Sanctum::actingAs($this->rabbi);
        $url = route('api.v1.voice-token', ['organization' => $this->organization->slug]);

        $this->postJson($url)->assertOk()->assertJson(['provider' => 'telnyx', 'token' => 'eyJ.jwt.token', 'number' => '+13415550100']);
        $this->postJson($url)->assertOk();

        $this->assertCount(1, $this->requestsTo('credential_connections'));
        $connection = $this->requestsTo('credential_connections')[0];
        $this->assertSame('texml', $connection['webhook_api_version']);
        $this->assertTrue($connection['outbound']['call_parking_enabled']);
        $this->assertSame(route('browser.connect', ['provider' => 'telnyx', 'organization' => $this->organization]), $connection['webhook_event_url']);
        $this->assertCount(1, $this->requestsTo('telephony_credentials'));
        $this->assertSame('gencredAbC123', $this->organization->users()->find($this->rabbi->id)->pivot->telnyx_sip_username);
    }

    public function test_a_call_from_the_app_is_matched_to_the_person_by_their_credential(): void
    {
        $this->organization->users()->updateExistingPivot($this->rabbi->id, ['telnyx_credential_id' => 'cred-1', 'telnyx_sip_username' => 'gencredAbC123']);
        $url = route('browser.connect', ['provider' => 'telnyx', 'organization' => $this->organization]);

        $this->telnyxFormPost($url, ['CallSid' => 'v3:app-1', 'From' => 'sip:gencredAbC123@sip.telnyx.com', 'To' => '+15105550123'])
            ->assertOk()
            ->assertSee('callerId="+13415550100"', false)
            ->assertSee('<Number>+15105550123</Number>', false);
        $this->assertSame($this->rabbi->id, Call::sole()->user_id);

        $this->telnyxFormPost($url, ['CallSid' => 'v3:app-2', 'From' => 'sip:gencredSomeoneElse@sip.telnyx.com', 'To' => '+15105550123'])
            ->assertSee('<Hangup/>', false)
            ->assertDontSee('<Dial', false);
    }

    public function test_a_new_api_key_forgets_what_was_set_up_in_the_old_account(): void
    {
        $this->organization->forceFill(['telnyx_texml_app_id' => 'texml-1', 'telnyx_messaging_profile_id' => 'mp-1', 'telnyx_credential_connection_id' => 'cc-1'])->save();
        $this->organization->users()->updateExistingPivot($this->rabbi->id, ['telnyx_credential_id' => 'cred-1', 'telnyx_sip_username' => 'gencredAbC123']);

        $this->organization->update(['telnyx_api_key' => 'KEYnew']);

        $organization = $this->organization->fresh();
        $this->assertNull($organization->telnyx_texml_app_id);
        $this->assertNull($organization->telnyx_messaging_profile_id);
        $this->assertNull($organization->telnyx_credential_connection_id);
        $this->assertNull($organization->users()->find($this->rabbi->id)->pivot->telnyx_credential_id);
    }

    public function test_settings_switch_an_organization_from_twilio_to_telnyx(): void
    {
        $organization = Organization::factory()->create();
        $organization->users()->attach($this->rabbi, ['role' => 'owner']);
        $this->signInToSettings($organization);

        // Like Twilio: save the account first, then pick from its numbers.
        Livewire::test(EditOrganization::class)
            ->set('data.telephony_provider', 'telnyx')
            ->set('data.telnyx_api_key', 'KEYtest')
            ->set('data.telnyx_public_key', $this->telnyxPublicKey)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('telnyx', $organization->fresh()->telephony_provider);
        Filament::setTenant($organization->fresh());

        Livewire::test(EditOrganization::class)
            ->set('data.telnyx_number_id', '1293384261075731500')
            ->call('save')
            ->assertHasNoErrors();

        $organization->refresh();
        $this->assertSame('telnyx', $organization->telephony_provider);
        $this->assertSame('+13415550101', $organization->phone_number);
        $this->assertSame('KEYtest', $organization->telnyx_api_key);
        $this->assertCount(1, $this->requestsTo('balance', 'GET'));
    }

    public function test_settings_wont_switch_provider_while_the_menu_is_on(): void
    {
        $organization = Organization::factory()->create(['voice_active' => true]);
        $organization->users()->attach($this->rabbi, ['role' => 'owner']);
        $this->signInToSettings($organization);

        Livewire::test(EditOrganization::class)
            ->set('data.telephony_provider', 'telnyx')
            ->set('data.telnyx_api_key', 'KEYtest')
            ->set('data.telnyx_public_key', $this->telnyxPublicKey)
            ->call('save');

        $this->assertSame('twilio', $organization->fresh()->telephony_provider);
        Http::assertNothingSent();
    }

    private function signInToSettings(Organization $organization): void
    {
        $this->actingAs($this->rabbi);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($organization);
        Filament::bootCurrentPanel();
    }
}
