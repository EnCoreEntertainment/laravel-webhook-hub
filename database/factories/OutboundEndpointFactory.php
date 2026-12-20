<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OutboundEndpoint>
 */
class OutboundEndpointFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'url' => 'https://93.184.216.34/webhook',
            'secret_encrypted' => 'whsec_'.Str::random(32),
            'events' => ['order.paid'],
            'active' => true,
            'consecutive_failures' => 0,
            'circuit_open_until' => null,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['active' => false]);
    }
}
