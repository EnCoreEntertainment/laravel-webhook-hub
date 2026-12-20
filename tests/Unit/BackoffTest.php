<?php

declare(strict_types=1);

use App\Services\Backoff;

beforeEach(function (): void {
    config(['webhook-hub.backoff_jitter_percent' => 0]);
    $this->backoff = new Backoff;
});

it('returns the configured inbound backoff schedule', function (): void {
    expect([
        $this->backoff->delay(1, 'inbound'),
        $this->backoff->delay(2, 'inbound'),
        $this->backoff->delay(3, 'inbound'),
        $this->backoff->delay(4, 'inbound'),
        $this->backoff->delay(5, 'inbound'),
    ])->toBe([10, 30, 60, 180, 600]);
});

it('returns the configured outbound backoff schedule', function (): void {
    expect([
        $this->backoff->delay(1, 'outbound'),
        $this->backoff->delay(2, 'outbound'),
        $this->backoff->delay(3, 'outbound'),
        $this->backoff->delay(4, 'outbound'),
        $this->backoff->delay(5, 'outbound'),
    ])->toBe([5, 30, 120, 600, 1800]);
});

it('clamps attempts beyond the schedule to the last step', function (): void {
    expect($this->backoff->delay(6, 'inbound'))->toBe(600)
        ->and($this->backoff->delay(0, 'outbound'))->toBe(5);
});

it('tracks max attempts and retry eligibility', function (): void {
    expect($this->backoff->maxAttempts('inbound'))->toBe(5)
        ->and($this->backoff->maxAttempts('outbound'))->toBe(5)
        ->and($this->backoff->shouldRetry(1, 'inbound'))->toBeTrue()
        ->and($this->backoff->shouldRetry(4, 'inbound'))->toBeTrue()
        ->and($this->backoff->shouldRetry(5, 'inbound'))->toBeFalse()
        ->and($this->backoff->shouldRetry(5, 'outbound'))->toBeFalse();
});

it('applies jitter inside the configured percentage bounds', function (): void {
    config([
        'webhook-hub.backoff_jitter_percent' => 20,
        'webhook-hub.inbound.backoff' => [100],
    ]);

    for ($i = 0; $i < 25; $i++) {
        $delay = $this->backoff->delay(1, 'inbound');

        expect($delay)->toBeGreaterThanOrEqual(80)
            ->and($delay)->toBeLessThanOrEqual(120);
    }
});

it('handles an empty or malformed backoff configuration safely', function (): void {
    config(['webhook-hub.inbound.backoff' => [], 'webhook-hub.inbound.max_attempts' => 0]);

    expect($this->backoff->delay(1, 'inbound'))->toBe(1)
        ->and($this->backoff->maxAttempts('inbound'))->toBe(1);
});
