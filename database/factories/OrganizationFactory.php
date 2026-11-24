<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Organization>
 */
class OrganizationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'timezone' => 'America/Los_Angeles',
            'latitude' => 37.9358,
            'longitude' => -122.3478,
            'twilio_account_sid' => 'AC'.str_repeat('0', 32),
            'twilio_auth_token' => 'test-auth-token',
            'phone_number' => '+13415550100',
        ];
    }

    /**
     * An organization on Telnyx instead of Twilio. Pass the base64 public key its webhooks are signed with.
     */
    public function telnyx(string $publicKey): static
    {
        return $this->state([
            'telephony_provider' => 'telnyx',
            'twilio_account_sid' => null,
            'twilio_auth_token' => null,
            'telnyx_api_key' => 'KEYtest',
            'telnyx_public_key' => $publicKey,
            'telnyx_number_id' => '1293384261075731499',
        ]);
    }

    public function withoutShabbosMode(): static
    {
        return $this->state(['shabbos_mode' => false]);
    }
}
