<?php

namespace Database\Factories;

use App\Models\Organization;
use App\Models\SpecialDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpecialDay>
 */
class SpecialDayFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => 'Thanksgiving',
            'kind' => 'closed',
            'starts_on' => now()->toDateString(),
            'ends_on' => null,
            'holiday' => null,
            'message' => null,
            'enabled' => true,
        ];
    }

    public function greeting(string $holiday, string $name): static
    {
        return $this->state(['kind' => 'greeting', 'name' => $name, 'holiday' => $holiday, 'starts_on' => null]);
    }
}
