<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\OutboundEndpoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin OutboundEndpoint
 */
class OutboundEndpointResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OutboundEndpoint $endpoint */
        $endpoint = $this->resource;

        return [
            'id' => $endpoint->id,
            'url' => $endpoint->url,
            'events' => $endpoint->events,
            'active' => $endpoint->active,
            'consecutive_failures' => $endpoint->consecutive_failures,
            'circuit_open_until' => $endpoint->circuit_open_until?->toIso8601String(),
            'created_at' => $endpoint->created_at?->toIso8601String(),
            'updated_at' => $endpoint->updated_at?->toIso8601String(),
        ];
    }
}
