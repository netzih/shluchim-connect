<?php

namespace Database\Factories;

use App\Models\Announcement;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'user_id' => null,
            'body' => 'Menorah lighting Sunday at 4:30 at the mall. See you there!',
            'recipients_count' => 0,
        ];
    }
}
