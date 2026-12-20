<?php

declare(strict_types=1);

$intList = static function (string $value): array {
    return array_values(array_map(static fn (string $item): int => (int) trim($item), explode(',', $value)));
};

$stringList = static function (string $value): array {
    return array_values(array_filter(array_map(static fn (string $item): string => strtolower(trim($item)), explode(',', $value)), static fn (string $item): bool => $item !== ''));
};

return [
    'inbound' => [
        'max_body_bytes' => (int) env('WEBHOOK_HUB_INBOUND_MAX_BYTES', 262144),
        'rate_limit_per_minute' => (int) env('WEBHOOK_HUB_INBOUND_RATE_LIMIT', 120),
        'max_attempts' => (int) env('WEBHOOK_HUB_INBOUND_MAX_ATTEMPTS', 5),
        'backoff' => $intList((string) env('WEBHOOK_HUB_INBOUND_BACKOFF', '10,30,60,180,600')),
    ],

    'outbound' => [
        'max_attempts' => (int) env('WEBHOOK_HUB_OUTBOUND_MAX_ATTEMPTS', 5),
        'backoff' => $intList((string) env('WEBHOOK_HUB_OUTBOUND_BACKOFF', '5,30,120,600,1800')),
        'connect_timeout_seconds' => (int) env('WEBHOOK_HUB_OUTBOUND_CONNECT_TIMEOUT', 3),
        'timeout_seconds' => (int) env('WEBHOOK_HUB_OUTBOUND_TIMEOUT', 5),
        'user_agent' => 'laravel-webhook-hub/1.0',
    ],

    'backoff_jitter_percent' => (int) env('WEBHOOK_HUB_BACKOFF_JITTER_PERCENT', 20),

    'circuit_breaker' => [
        'failure_threshold' => (int) env('WEBHOOK_HUB_CIRCUIT_FAILURE_THRESHOLD', 10),
        'open_minutes' => (int) env('WEBHOOK_HUB_CIRCUIT_OPEN_MINUTES', 15),
        'probe_lease_seconds' => (int) env('WEBHOOK_HUB_CIRCUIT_PROBE_LEASE_SECONDS', 60),
    ],

    'queues' => [
        'inbound' => (string) env('WEBHOOK_HUB_QUEUE_INBOUND', 'webhooks-in'),
        'outbound' => (string) env('WEBHOOK_HUB_QUEUE_OUTBOUND', 'webhooks-out'),
    ],

    'ssrf' => [
        'allow_private' => (bool) env('ALLOW_PRIVATE_ENDPOINTS', false),
        'allowed_hosts' => $stringList((string) env('SSRF_ALLOWED_HOSTS', '')),
    ],

    'retention_days' => (int) env('WEBHOOK_HUB_RETENTION_DAYS', env('CLEANUP_RETENTION_DAYS', 30)),
    'stale_after_minutes' => (int) env('WEBHOOK_HUB_STALE_AFTER_MINUTES', env('STALE_AFTER_MINUTES', 10)),

    'api_rate_limit_per_minute' => (int) env('WEBHOOK_HUB_API_RATE_LIMIT', 60),
];
