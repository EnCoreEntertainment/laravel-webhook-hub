<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookEvent>
 */
class WebhookEventFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $externalId = (string) Str::uuid();
        $payload = [
            'external_id' => $externalId,
            'type' => 'order.paid',
            'data' => [
                'amount_minor' => 1500,
                'paid_at' => now()->toIso8601String(),
            ],
        ];

        return [
            'tenant_id' => Tenant::factory(),
            'source_id' => WebhookSource::factory(),
            'external_id' => $externalId,
            'event_type' => 'order.paid',
            'payload' => $payload,
            'raw_size' => strlen((string) json_encode($payload)),
            'signature_valid' => true,
            'status' => WebhookEvent::STATUS_RECEIVED,
            'attempts' => 0,
            'last_error' => null,
            'request_id' => (string) Str::uuid(),
            'received_at' => now(),
            'processed_at' => null,
        ];
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => WebhookEvent::STATUS_FAILED,
            'attempts' => 5,
            'last_error' => 'Simulated failure',
        ]);
    }

    public function processed(): static
    {
        return $this->state(fn (): array => [
            'status' => WebhookEvent::STATUS_PROCESSED,
            'attempts' => 1,
            'processed_at' => now(),
        ]);
    }
}
