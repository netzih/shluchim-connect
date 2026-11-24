<?php

namespace Database\Factories;

use App\Models\Extension;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Extension>
 */
class ExtensionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'digit' => 1,
            'name' => 'Rabbi '.fake()->lastName(),
            'phone' => '+1510555'.fake()->numerify('####'),
            'enabled' => true,
        ];
    }
}
