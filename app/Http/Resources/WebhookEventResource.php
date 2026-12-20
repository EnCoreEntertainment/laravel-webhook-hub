<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\WebhookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin WebhookEvent
 */
class WebhookEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WebhookEvent $event */
        $event = $this->resource;

        return [
            'id' => $event->id,
            'source_id' => $event->source_id,
            'external_id' => $event->external_id,
            'event_type' => $event->event_type,
            'status' => $event->status,
            'attempts' => $event->attempts,
            'last_error' => $event->last_error,
            'request_id' => $event->request_id,
            'payload' => $event->payload,
            'received_at' => $event->received_at?->toIso8601String(),
            'processed_at' => $event->processed_at?->toIso8601String(),
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }
}
