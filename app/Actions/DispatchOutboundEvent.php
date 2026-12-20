<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\SendOutboundWebhook;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\WebhookEvent;
use Illuminate\Support\Str;

class DispatchOutboundEvent
{
    /**
     * Create outbound deliveries for all active subscribed endpoints of the
     * event's tenant. Existing deliveries for the same event+endpoint are
     * reused so redrive never creates duplicates.
     *
     * @param  array<string, mixed>  $data
     */
    public function handle(WebhookEvent $event, string $eventType, array $data): int
    {
        $occurredAt = ($event->received_at ?? now())->toIso8601String();
        $created = 0;

        $endpoints = OutboundEndpoint::withoutGlobalScope('tenant')
            ->where('tenant_id', $event->tenant_id)
            ->where('active', true)
            ->get()
            ->filter(static fn (OutboundEndpoint $endpoint): bool => $endpoint->subscribesTo($eventType));

        foreach ($endpoints as $endpoint) {
            $webhookId = (string) Str::uuid();
            $payload = [
                'id' => $webhookId,
                'type' => $eventType,
                'data' => $data,
                'occurred_at' => $occurredAt,
            ];

            $delivery = OutboundDelivery::withoutGlobalScope('tenant')->firstOrCreate(
                [
                    'endpoint_id' => $endpoint->id,
                    'webhook_event_id' => $event->id,
                ],
                [
                    'tenant_id' => $event->tenant_id,
                    'event_type' => $eventType,
                    'webhook_id' => $webhookId,
                    'payload' => $payload,
                    'status' => OutboundDelivery::STATUS_PENDING,
                    'attempts' => 0,
                    'next_attempt_at' => now(),
                ],
            );

            if ($delivery->wasRecentlyCreated) {
                $created++;
                SendOutboundWebhook::dispatch($delivery->id)->afterCommit();
            }
        }

        return $created;
    }
}
