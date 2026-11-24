<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'organization_id' => fn (array $attributes) => Conversation::find($attributes['conversation_id'])->organization_id,
            'direction' => 'inbound',
            'body' => fake()->sentence(),
            'provider_sid' => 'SM'.fake()->unique()->md5(),
            'status' => 'received',
        ];
    }

    public function outbound(): static
    {
        return $this->state(['direction' => 'outbound', 'status' => 'delivered']);
    }
}
