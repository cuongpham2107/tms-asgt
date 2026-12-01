<?php

namespace Database\Factories;

use App\Models\Location;
use App\Models\RouteTravelTime;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RouteTravelTime>
 */
class RouteTravelTimeFactory extends Factory
{
    protected $model = RouteTravelTime::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'from_location_id' => Location::factory(),
            'to_location_id' => Location::factory(),
            'standard_minutes' => $this->faker->randomElement([5, 10, 30, 35, 50, 60]),
            'is_active' => true,
            'note' => null,
        ];
    }
}
