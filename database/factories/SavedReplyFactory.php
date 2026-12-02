<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\SavedReply;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SavedReply>
 */
class SavedReplyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'title' => 'Service times',
            'body' => 'Shacharis is at 8:30 on Sunday and 7:00 on weekdays. We would love to see you!',
        ];
    }
}
