<?php

namespace Database\Factories;

use App\Models\Conversation;
use App\Models\ConversationNote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ConversationNote>
 */
class ConversationNoteFactory extends Factory
{
    public function definition(): array
    {
        return [
            'conversation_id' => Conversation::factory(),
            'organization_id' => fn (array $attributes): int => Conversation::find($attributes['conversation_id'])->organization_id,
            'user_id' => null,
            'body' => 'Prefers texts to calls.',
        ];
    }
}
