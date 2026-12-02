<?php

namespace Database\Factories;

use App\Models\Kiosk;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Kiosk>
 */
class KioskFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => 'Kiosk '.fake()->unique()->numberBetween(1, 999),
            'branch' => fake()->city(),
            'shopify_customer_id' => fake()->unique()->numberBetween(1_000_000_000, 9_999_999_999),
            'paymob_terminal_id' => (string) fake()->numberBetween(100000, 999999),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
