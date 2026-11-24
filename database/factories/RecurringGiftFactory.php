<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\RecurringGift;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecurringGift>
 */
class RecurringGiftFactory extends Factory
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
            'amount_cents' => 3600,
            'day_of_month' => 15,
            'next_charge_on' => now()->toDateString(),
            'donor_name' => fake()->name(),
            'donor_email' => fake()->safeEmail(),
        ];
    }
}
