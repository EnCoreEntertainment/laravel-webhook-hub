<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OutboundEndpoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CircuitBreaker
{
    /**
     * Check whether a delivery may be sent now. When the circuit is open the
     * caller should postpone the job. Once the open period has elapsed, a
     * single caller atomically acquires a half-open probe lease.
     *
     * @return array{allowed: bool, retry_after: int}
     */
    public function tryAcquire(OutboundEndpoint $endpoint): array
    {
        $openUntil = $endpoint->circuit_open_until;

        if ($openUntil === null) {
            return ['allowed' => true, 'retry_after' => 0];
        }

        $now = now()->getTimestamp();
        $openUntilTimestamp = $openUntil->getTimestamp();

        if ($now < $openUntilTimestamp) {
            return [
                'allowed' => false,
                'retry_after' => max(1, $openUntilTimestamp - $now),
            ];
        }

        if (Cache::add($this->probeKey($endpoint->id), 1, $this->probeLeaseSeconds())) {
            return ['allowed' => true, 'retry_after' => 0];
        }

        return ['allowed' => false, 'retry_after' => 5];
    }

    /**
     * Record the outcome of a delivery HTTP attempt and release any half-open
     * probe lease held by this worker.
     */
    public function finish(OutboundEndpoint $endpoint, bool $success): void
    {
        Cache::forget($this->probeKey($endpoint->id));

        DB::transaction(function () use ($endpoint, $success): void {
            /** @var OutboundEndpoint|null $fresh */
            $fresh = OutboundEndpoint::withoutGlobalScope('tenant')
                ->whereKey($endpoint->id)
                ->lockForUpdate()
                ->first();

            if ($fresh === null) {
                return;
            }

            if ($success) {
                $fresh->consecutive_failures = 0;
                $fresh->circuit_open_until = null;
            } else {
                $fresh->consecutive_failures = $fresh->consecutive_failures + 1;

                if ($fresh->consecutive_failures >= $this->failureThreshold()) {
                    $fresh->circuit_open_until = now()->addMinutes($this->openMinutes());
                }
            }

            $fresh->save();
            $endpoint->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    public function releaseProbe(OutboundEndpoint $endpoint): void
    {
        Cache::forget($this->probeKey($endpoint->id));
    }

    public function isOpen(OutboundEndpoint $endpoint): bool
    {
        return $endpoint->circuit_open_until !== null
            && now()->getTimestamp() < $endpoint->circuit_open_until->getTimestamp();
    }

    private function probeKey(int $endpointId): string
    {
        return "webhook-hub:circuit-probe:{$endpointId}";
    }

    private function failureThreshold(): int
    {
        return max(1, (int) config('webhook-hub.circuit_breaker.failure_threshold', 10));
    }

    private function openMinutes(): int
    {
        return max(1, (int) config('webhook-hub.circuit_breaker.open_minutes', 15));
    }

    private function probeLeaseSeconds(): int
    {
        return max(1, (int) config('webhook-hub.circuit_breaker.probe_lease_seconds', 60));
    }
}
