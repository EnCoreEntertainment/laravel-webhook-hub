<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OutboundDelivery;

class DeliverySigner
{
    public function sign(string $secret, string|int $timestamp, string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public function verify(string $secret, string|int $timestamp, string $body, ?string $signature): bool
    {
        if ($signature === null || trim($signature) === '') {
            return false;
        }

        $provided = strtolower(trim($signature));

        if (str_starts_with($provided, 'sha256=')) {
            $provided = substr($provided, 7);
        }

        if ($provided === '' || ! ctype_xdigit($provided)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$body, $secret), $provided);
    }

    /**
     * @return array<string, string>
     */
    public function headers(OutboundDelivery $delivery, string $secret, string $body, ?int $timestamp = null): array
    {
        $timestamp ??= now()->timestamp;

        return [
            'X-Webhook-Id' => $delivery->webhook_id,
            'X-Webhook-Timestamp' => (string) $timestamp,
            'X-Webhook-Signature' => $this->sign($secret, $timestamp, $body),
            'Content-Type' => 'application/json',
            'User-Agent' => (string) config('webhook-hub.outbound.user_agent', 'laravel-webhook-hub/1.0'),
        ];
    }
}
