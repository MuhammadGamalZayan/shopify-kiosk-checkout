<?php

namespace Database\Factories;

use App\Enums\KioskRole;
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
            'role' => KioskRole::Kiosk,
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

    public function cashier(): static
    {
        return $this->state(['name' => 'Cashier', 'role' => KioskRole::Cashier, 'paymob_terminal_id' => null]);
    }

    public function kitchen(): static
    {
        return $this->state(['name' => 'Kitchen', 'role' => KioskRole::Kitchen, 'paymob_terminal_id' => null]);
    }
}
