<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutboundDelivery;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutboundDelivery
 */
class OutboundDeliveryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OutboundDelivery $delivery */
        $delivery = $this->resource;

        return [
            'id' => $delivery->id,
            'endpoint_id' => $delivery->endpoint_id,
            'webhook_event_id' => $delivery->webhook_event_id,
            'event_type' => $delivery->event_type,
            'webhook_id' => $delivery->webhook_id,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'next_attempt_at' => $delivery->next_attempt_at?->toIso8601String(),
            'last_response_code' => $delivery->last_response_code,
            'last_error' => $delivery->last_error,
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'payload' => $delivery->payload,
            'created_at' => $delivery->created_at?->toIso8601String(),
            'attempt_history' => DeliveryAttemptResource::collection(
                $this->whenLoaded('attemptHistory', fn () => $delivery->attemptHistory),
            ),
        ];
    }
}
