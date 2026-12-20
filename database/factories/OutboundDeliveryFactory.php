<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OutboundDelivery>
 */
class OutboundDeliveryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $webhookId = (string) Str::uuid();

        return [
            'tenant_id' => Tenant::factory(),
            'endpoint_id' => OutboundEndpoint::factory(),
            'webhook_event_id' => null,
            'event_type' => 'order.paid',
            'webhook_id' => $webhookId,
            'payload' => [
                'id' => $webhookId,
                'type' => 'order.paid',
                'data' => [
                    'external_id' => (string) Str::uuid(),
                    'status' => 'paid',
                    'amount_minor' => 1500,
                    'paid_at' => now()->toIso8601String(),
                ],
                'occurred_at' => now()->toIso8601String(),
            ],
            'status' => OutboundDelivery::STATUS_PENDING,
            'attempts' => 0,
            'next_attempt_at' => null,
            'last_response_code' => null,
            'last_error' => null,
            'delivered_at' => null,
        ];
    }

    public function dead(): static
    {
        return $this->state(fn (): array => [
            'status' => OutboundDelivery::STATUS_DEAD,
            'attempts' => 5,
            'last_error' => 'HTTP 500',
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => OutboundDelivery::STATUS_FAILED,
            'attempts' => 1,
            'last_response_code' => 400,
            'last_error' => 'HTTP 400',
        ]);
    }
}
