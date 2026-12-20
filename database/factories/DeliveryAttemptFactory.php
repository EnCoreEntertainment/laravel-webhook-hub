<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\DeliveryAttempt;
use App\Models\OutboundDelivery;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DeliveryAttempt>
 */
class DeliveryAttemptFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'delivery_id' => OutboundDelivery::factory(),
            'attempt' => 1,
            'status_code' => 200,
            'response_ms' => 50,
            'error' => null,
            'started_at' => now(),
            'finished_at' => now(),
        ];
    }
}
