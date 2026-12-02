<?php

namespace Database\Factories;

use App\Models\SignupRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SignupRequest>
 */
class SignupRequestFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Rabbi '.fake()->firstName(),
            'chabad_house' => 'Chabad of '.fake()->city(),
            'city' => fake()->city(),
            'phone' => '+1555555'.fake()->numerify('####'),
            'email' => fake()->safeEmail(),
            'message' => null,
        ];
    }
}
