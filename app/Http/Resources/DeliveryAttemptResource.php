<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\DeliveryAttempt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DeliveryAttempt
 */
class DeliveryAttemptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DeliveryAttempt $attempt */
        $attempt = $this->resource;

        return [
            'id' => $attempt->id,
            'attempt' => $attempt->attempt,
            'status_code' => $attempt->status_code,
            'response_ms' => $attempt->response_ms,
            'error' => $attempt->error,
            'started_at' => $attempt->started_at?->toIso8601String(),
            'finished_at' => $attempt->finished_at?->toIso8601String(),
        ];
    }
}
