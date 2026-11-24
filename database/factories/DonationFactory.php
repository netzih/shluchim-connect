<?php

namespace Database\Factories;

use App\Models\Donation;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Donation>
 */
class DonationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'source' => 'web',
            'processor' => 'stripe',
            'amount_cents' => fake()->randomElement([1800, 3600, 18000]),
            'status' => 'succeeded',
            'charge_id' => 'pi_'.fake()->unique()->bothify('????????????'),
            'card_brand' => 'Visa',
            'card_last4' => '4242',
            'donor_name' => fake()->name(),
            'donor_email' => fake()->safeEmail(),
        ];
    }
}
