<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Telephony\TwilioProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeTwilioHttpClient;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;

class TwilioProviderTest extends TestCase
{
    use RefreshDatabase;

    private function fakeTwilio(array $responses): FakeTwilioHttpClient
    {
        $fake = new FakeTwilioHttpClient($responses);
        $this->app->instance(HttpClient::class, $fake);

        return $fake;
    }

    /**
     * @return array<string, mixed>
     */
    private function number(string $sid, string $phone, bool $voice): array
    {
        return [
            'sid' => $sid,
            'phone_number' => $phone,
            'friendly_name' => '('.substr($phone, 2, 3).') '.substr($phone, 5, 3).'-'.substr($phone, 8),
            'capabilities' => ['voice' => $voice, 'sms' => true, 'mms' => true, 'fax' => false],
        ];
    }

    public function test_lists_only_voice_capable_numbers(): void
    {
        $this->fakeTwilio([
            'IncomingPhoneNumbers.json' => [
                'incoming_phone_numbers' => [
                    $this->number('PN1', '+13415550100', true),
                    $this->number('PN2', '+18445550100', false),
                ],
                'next_page_uri' => null,
            ],
        ]);

        $numbers = (new TwilioProvider(Organization::factory()->create()))->voiceNumbers();

        $this->assertSame(['PN1'], array_keys($numbers));
        $this->assertSame('(341) 555-0100', $numbers['PN1']);
    }

    public function test_activating_points_the_number_at_this_app(): void
    {
        $organization = Organization::factory()->create(['twilio_number_sid' => 'PN1']);
        $fake = $this->fakeTwilio(['IncomingPhoneNumbers/PN1.json' => $this->number('PN1', '+13415550100', true)]);

        (new TwilioProvider($organization))->activateVoice();

        $this->assertTrue($organization->fresh()->voice_active);
        $this->assertSame('POST', $fake->requests[0]['method']);
        $this->assertSame(route('voice.incoming', ['provider' => 'twilio', 'organization' => $organization]), $fake->requests[0]['data']['VoiceUrl']);
    }
}
