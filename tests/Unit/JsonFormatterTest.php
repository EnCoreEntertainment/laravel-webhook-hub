<?php

declare(strict_types=1);

use App\Logging\JsonFormatter;
use Monolog\Level;
use Monolog\LogRecord;

it('formats logs as JSON and redacts sensitive context keys recursively', function (): void {
    $record = new LogRecord(
        datetime: new DateTimeImmutable('2026-01-01T00:00:00+00:00'),
        channel: 'stderr',
        level: Level::Info,
        message: 'inbound webhook accepted',
        context: [
            'request_id' => 'req-123',
            'tenant_id' => 7,
            'event_id' => 42,
            'signature' => 'sha256=secret-signature',
            'Authorization' => 'Bearer super-secret',
            'nested' => [
                'client_secret' => 'top-secret',
                'password' => 'p@ss',
                'safe' => 'value',
            ],
            'items' => [
                ['api_key' => 'key-123', 'ok' => true],
            ],
        ],
        extra: ['X-Signature' => 'extra-secret'],
    );

    $output = (new JsonFormatter)->format($record);
    $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

    expect($decoded['message'])->toBe('inbound webhook accepted')
        ->and($decoded['context']['request_id'])->toBe('req-123')
        ->and($decoded['context']['tenant_id'])->toBe(7)
        ->and($decoded['context']['event_id'])->toBe(42)
        ->and($decoded['context']['signature'])->toBe('[REDACTED]')
        ->and($decoded['context']['Authorization'])->toBe('[REDACTED]')
        ->and($decoded['context']['nested']['client_secret'])->toBe('[REDACTED]')
        ->and($decoded['context']['nested']['password'])->toBe('[REDACTED]')
        ->and($decoded['context']['nested']['safe'])->toBe('value')
        ->and($decoded['context']['items'][0]['api_key'])->toBe('[REDACTED]')
        ->and($decoded['context']['items'][0]['ok'])->toBeTrue()
        ->and($decoded['extra']['X-Signature'])->toBe('[REDACTED]')
        ->and($output)->not->toContain('secret-signature')
        ->and($output)->not->toContain('super-secret');
});
