<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Conversation>
 */
class ConversationFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'phone' => '+1415555'.fake()->unique()->numerify('####'),
            'last_activity_at' => now(),
        ];
    }
}
