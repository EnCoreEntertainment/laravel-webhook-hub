<?php

declare(strict_types=1);

use App\Jobs\SendOutboundWebhook;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Services\Backoff;
use App\Services\CircuitBreaker;
use App\Services\DeliverySigner;
use App\Services\OutboundWebhookSender;
use App\Services\SsrfGuard;
use App\Services\WebhookMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

afterEach(function (): void {
    Carbon::setTestNow();
});

function breakerEndpoint(array $attributes = []): OutboundEndpoint
{
    $tenant = Tenant::factory()->create();

    return OutboundEndpoint::factory()->create([
        'tenant_id' => $tenant->id,
        'url' => 'https://93.184.216.34/webhook',
        'secret_encrypted' => 'whsec_breaker_secret',
        'events' => ['order.paid'],
        'active' => true,
        'consecutive_failures' => 0,
        'circuit_open_until' => null,
        ...$attributes,
    ]);
}

function breakerDelivery(OutboundEndpoint $endpoint): OutboundDelivery
{
    return OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_PENDING,
        'attempts' => 0,
    ]);
}

function sendOutboundJob(int $deliveryId): SendOutboundWebhook
{
    $job = new SendOutboundWebhook($deliveryId);
    $job->withFakeQueueInteractions();
    $job->handle(
        app(DeliverySigner::class),
        app(SsrfGuard::class),
        app(CircuitBreaker::class),
        app(OutboundWebhookSender::class),
        app(Backoff::class),
        app(WebhookMetrics::class),
    );

    return $job;
}

it('opens the circuit after 10 consecutive failures for 15 minutes and resets on success', function (): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    $breaker = app(CircuitBreaker::class);
    $endpoint = breakerEndpoint();

    expect($breaker->tryAcquire($endpoint))->toBe(['allowed' => true, 'retry_after' => 0]);

    for ($i = 1; $i <= 9; $i++) {
        $breaker->finish($endpoint, false);
        expect($endpoint->fresh()->consecutive_failures)->toBe($i)
            ->and($endpoint->fresh()->circuit_open_until)->toBeNull()
            ->and($breaker->isOpen($endpoint->fresh()))->toBeFalse();
    }

    $breaker->finish($endpoint, false);
    $fresh = $endpoint->fresh();
    expect($fresh->consecutive_failures)->toBe(10)
        ->and($fresh->circuit_open_until?->equalTo(now()->addMinutes(15)))->toBeTrue()
        ->and($breaker->isOpen($fresh))->toBeTrue();

    $decision = $breaker->tryAcquire($fresh);
    expect($decision['allowed'])->toBeFalse()
        ->and($decision['retry_after'])->toBe(900);

    Carbon::setTestNow(now()->addMinutes(14)->addSeconds(59));
    $decision = $breaker->tryAcquire($fresh);
    expect($decision['allowed'])->toBeFalse()
        ->and($decision['retry_after'])->toBe(1);

    Carbon::setTestNow(now()->addSeconds(2));
    expect($breaker->isOpen($fresh))->toBeFalse();

    // First caller after the open window acquires the half-open probe lease.
    $first = $breaker->tryAcquire($fresh);
    $second = $breaker->tryAcquire($fresh);
    expect($first)->toBe(['allowed' => true, 'retry_after' => 0])
        ->and($second)->toBe(['allowed' => false, 'retry_after' => 5]);

    // A successful probe closes the circuit and resets the failure counter.
    $breaker->finish($fresh, true);
    $recovered = $fresh->fresh();
    expect($recovered->consecutive_failures)->toBe(0)
        ->and($recovered->circuit_open_until)->toBeNull()
        ->and($breaker->isOpen($recovered))->toBeFalse()
        ->and($breaker->tryAcquire($recovered))->toBe(['allowed' => true, 'retry_after' => 0]);
});

it('reopens the circuit after a failed half-open probe and releases leases on probe failure', function (): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    $breaker = app(CircuitBreaker::class);
    $endpoint = breakerEndpoint([
        'consecutive_failures' => 10,
        'circuit_open_until' => now()->subSecond(),
    ]);

    expect($breaker->tryAcquire($endpoint)['allowed'])->toBeTrue();
    expect($breaker->tryAcquire($endpoint)['allowed'])->toBeFalse();

    $breaker->finish($endpoint, false);
    $fresh = $endpoint->fresh();
    expect($fresh->consecutive_failures)->toBe(11)
        ->and($fresh->circuit_open_until?->equalTo(now()->addMinutes(15)))->toBeTrue();

    // Lease was forgotten by finish(), so after the new window a probe can run again.
    Carbon::setTestNow(now()->addMinutes(15)->addSecond());
    expect($breaker->tryAcquire($fresh)['allowed'])->toBeTrue();

    // releaseProbe() frees the lease for another attempt.
    $breaker->releaseProbe($fresh);
    expect($breaker->tryAcquire($fresh)['allowed'])->toBeTrue();
});

it('skips sending while the circuit is open, postpones the job, and recovers with a single probe after 15 minutes', function (): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    config(['webhook-hub.backoff_jitter_percent' => 0]);
    Queue::fake();
    $endpoint = breakerEndpoint();

    $responseStatus = 500;
    Http::fake(function () use (&$responseStatus) {
        return Http::response('stub', $responseStatus);
    });

    for ($i = 1; $i <= 10; $i++) {
        $delivery = breakerDelivery($endpoint);
        $job = sendOutboundJob($delivery->id);
        $job->assertReleased(5);
        expect($delivery->fresh()->status)->toBe(OutboundDelivery::STATUS_PENDING)
            ->and($delivery->fresh()->attempts)->toBe(1);
    }

    $opened = $endpoint->fresh();
    expect($opened->consecutive_failures)->toBe(10)
        ->and($opened->circuit_open_until?->equalTo(now()->addMinutes(15)))->toBeTrue();
    Http::assertSentCount(10);

    // While the circuit is open the delivery is not sent and its attempt is not consumed.
    $blocked = breakerDelivery($endpoint);
    $blockedJob = sendOutboundJob($blocked->id);
    $blockedJob->assertReleased(900);

    $blocked->refresh();
    expect($blocked->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($blocked->attempts)->toBe(0)
        ->and($blocked->next_attempt_at?->equalTo($opened->circuit_open_until))->toBeTrue()
        ->and($blocked->last_error)->toBeNull();
    Http::assertSentCount(10);

    // Another delivery arriving while open is also postponed without HTTP.
    $blocked2 = breakerDelivery($endpoint);
    $job2 = sendOutboundJob($blocked2->id);
    $job2->assertReleased(900);
    Http::assertSentCount(10);

    // After the pause the next delivery becomes the single half-open probe.
    Carbon::setTestNow(now()->addMinutes(15)->addSecond());
    $responseStatus = 200;

    // Simulate another worker already holding the probe lease: this delivery must wait.
    $leaseDelivery = breakerDelivery($endpoint);
    Cache::add('webhook-hub:circuit-probe:'.$endpoint->id, 1, 60);
    $leaseJob = sendOutboundJob($leaseDelivery->id);
    $leaseJob->assertReleased(5);
    expect($leaseDelivery->fresh()->attempts)->toBe(0)
        ->and($leaseDelivery->fresh()->status)->toBe(OutboundDelivery::STATUS_PENDING);
    Http::assertSentCount(10);

    // Release the lease and let a probe run successfully.
    Cache::forget('webhook-hub:circuit-probe:'.$endpoint->id);
    $probeJob = sendOutboundJob($blocked->id);
    $probeJob->assertNotReleased();

    $blocked->refresh();
    $recovered = $endpoint->fresh();
    expect($blocked->status)->toBe(OutboundDelivery::STATUS_DELIVERED)
        ->and($blocked->attempts)->toBe(1)
        ->and($recovered->consecutive_failures)->toBe(0)
        ->and($recovered->circuit_open_until)->toBeNull();
    Http::assertSentCount(11);
});

it('reopens the circuit when the half-open probe fails', function (): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    Queue::fake();
    $endpoint = breakerEndpoint([
        'consecutive_failures' => 10,
        'circuit_open_until' => now()->subSecond(),
    ]);
    $delivery = breakerDelivery($endpoint);

    Http::fake(['*' => Http::response('still down', 500)]);

    $job = sendOutboundJob($delivery->id);
    $job->assertReleased(5);

    $fresh = $endpoint->fresh();
    expect($fresh->consecutive_failures)->toBe(11)
        ->and($fresh->circuit_open_until?->equalTo(now()->addMinutes(15)))->toBeTrue()
        ->and($delivery->fresh()->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->fresh()->attempts)->toBe(1);
});
