<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'external_id' => (string) Str::uuid(),
            'status' => 'pending',
            'amount_minor' => fake()->numberBetween(100, 100000),
            'paid_at' => null,
        ];
    }
}
