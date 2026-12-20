<?php

declare(strict_types=1);

use App\Actions\DispatchOutboundEvent;
use App\Actions\RedriveDelivery;
use App\Jobs\SendOutboundWebhook;
use App\Models\AuditLog;
use App\Models\DeliveryAttempt;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use App\Services\Backoff;
use App\Services\CircuitBreaker;
use App\Services\DeliverySigner;
use App\Services\OutboundWebhookSender;
use App\Services\SsrfGuard;
use App\Services\WebhookMetrics;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

afterEach(function (): void {
    Carbon::setTestNow();
});

function outboundEndpoint(array $attributes = []): OutboundEndpoint
{
    $tenant = Tenant::factory()->create();

    return OutboundEndpoint::factory()->create([
        'tenant_id' => $tenant->id,
        'url' => 'https://93.184.216.34/webhook',
        'secret_encrypted' => 'whsec_test_outbound_secret',
        'events' => ['order.paid'],
        'active' => true,
        ...$attributes,
    ]);
}

function outboundDelivery(OutboundEndpoint $endpoint, array $attributes = []): OutboundDelivery
{
    return OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_PENDING,
        'attempts' => 0,
        ...$attributes,
    ]);
}

function runSendOutboundWebhookJob(int $deliveryId): SendOutboundWebhook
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

it('dispatches deliveries only to active endpoints of the tenant subscribed to the event type', function (): void {
    Queue::fake();
    $tenant = Tenant::factory()->create();
    $source = WebhookSource::factory()->create(['tenant_id' => $tenant->id, 'secret_encrypted' => 'secret']);
    $event = WebhookEvent::withoutGlobalScope('tenant')->create([
        'tenant_id' => $tenant->id,
        'source_id' => $source->id,
        'external_id' => 'order-dispatch',
        'event_type' => 'order.paid',
        'payload' => orderPaidPayload('order-dispatch'),
        'raw_size' => 100,
        'signature_valid' => true,
        'status' => WebhookEvent::STATUS_PROCESSED,
        'attempts' => 1,
        'received_at' => now(),
    ]);

    $subscribed = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id, 'events' => ['order.paid'], 'active' => true]);
    OutboundEndpoint::factory()->inactive()->create(['tenant_id' => $tenant->id, 'events' => ['order.paid']]);
    OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id, 'events' => ['order.refunded'], 'active' => true]);
    OutboundEndpoint::factory()->create(['tenant_id' => Tenant::factory()->create()->id, 'events' => ['order.paid'], 'active' => true]);

    $dispatcher = app(DispatchOutboundEvent::class);
    $createdFirst = $dispatcher->handle($event, 'order.paid', ['external_id' => 'order-dispatch', 'amount_minor' => 1500]);
    $createdSecond = $dispatcher->handle($event, 'order.paid', ['external_id' => 'order-dispatch', 'amount_minor' => 1500]);

    expect($createdFirst)->toBe(1)
        ->and($createdSecond)->toBe(0);

    $deliveries = OutboundDelivery::withoutGlobalScope('tenant')->get();
    expect($deliveries)->toHaveCount(1);
    $delivery = $deliveries->first();
    expect($delivery->endpoint_id)->toBe($subscribed->id)
        ->and($delivery->tenant_id)->toBe($tenant->id)
        ->and($delivery->webhook_event_id)->toBe($event->id)
        ->and($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->payload['type'])->toBe('order.paid')
        ->and($delivery->payload['id'])->toBe($delivery->webhook_id)
        ->and($delivery->payload['data'])->toBe(['external_id' => 'order-dispatch', 'amount_minor' => 1500]);

    Queue::assertPushed(SendOutboundWebhook::class, 1);
});

it('delivers a signed webhook on 2xx and records the attempt', function (): void {
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);
    $captured = null;

    Http::fake(function (ClientRequest $request) use (&$captured) {
        $captured = $request;

        return Http::response('ok', 200);
    });

    $job = runSendOutboundWebhookJob($delivery->id);
    $job->assertNotReleased();

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_DELIVERED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_response_code)->toBe(200)
        ->and($delivery->last_error)->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->delivered_at)->not->toBeNull();

    $attempts = DeliveryAttempt::where('delivery_id', $delivery->id)->get();
    expect($attempts)->toHaveCount(1);
    $attempt = $attempts->first();
    expect($attempt->attempt)->toBe(1)
        ->and($attempt->status_code)->toBe(200)
        ->and($attempt->error)->toBeNull()
        ->and($attempt->response_ms)->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($attempt->finished_at)->not->toBeNull();

    expect($captured)->not->toBeNull();
    $body = $captured->body();
    expect(json_decode($body, true, 512, JSON_THROW_ON_ERROR))->toBe($delivery->payload);

    $headers = $captured->headers();
    $webhookId = $headers['X-Webhook-Id'][0] ?? null;
    $timestamp = $headers['X-Webhook-Timestamp'][0] ?? null;
    $signature = $headers['X-Webhook-Signature'][0] ?? null;
    $contentType = $headers['Content-Type'][0] ?? null;
    $userAgent = $headers['User-Agent'][0] ?? null;

    expect($webhookId)->toBe($delivery->webhook_id)
        ->and($timestamp)->toBeString()
        ->and(ctype_digit((string) $timestamp))->toBeTrue()
        ->and($signature)->toBeString()->toStartWith('sha256=')
        ->and($contentType)->toBe('application/json')
        ->and($userAgent)->toBe('laravel-webhook-hub/1.0');

    $signer = app(DeliverySigner::class);
    expect($signer->verify('whsec_test_outbound_secret', (string) $timestamp, $body, (string) $signature))->toBeTrue()
        ->and($signer->verify('wrong-secret', (string) $timestamp, $body, (string) $signature))->toBeFalse();

    Http::assertSentCount(1);
});

it('fails permanently without retry on 4xx responses other than 408/429 and on redirects', function (int $status): void {
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);

    Http::fake(['*' => Http::response('error', $status)]);

    $job = runSendOutboundWebhookJob($delivery->id);
    $job->assertNotReleased();

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_FAILED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_response_code)->toBe($status)
        ->and($delivery->last_error)->toContain((string) $status)
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->delivered_at)->toBeNull();

    $attempt = DeliveryAttempt::where('delivery_id', $delivery->id)->firstOrFail();
    expect($attempt->attempt)->toBe(1)
        ->and($attempt->status_code)->toBe($status)
        ->and($attempt->error)->toContain((string) $status);

    Http::assertSentCount(1);
})->with([
    '400' => [400],
    '401' => [401],
    '403' => [403],
    '404' => [404],
    '422' => [422],
    '302 redirect' => [302],
]);

it('retries 408, 429 and 5xx responses with backoff and moves the delivery to DLQ after 5 attempts', function (int $status, array $expectedDelays): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    config([
        'webhook-hub.backoff_jitter_percent' => 0,
        'webhook-hub.outbound.backoff' => [5, 30, 120, 600, 1800],
        'webhook-hub.outbound.max_attempts' => 5,
    ]);
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);

    Http::fake(['*' => Http::response('retry me', $status)]);

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        runSendOutboundWebhookJob($delivery->id);
        $delivery->refresh();

        expect($delivery->attempts)->toBe($attempt)
            ->and($delivery->last_response_code)->toBe($status)
            ->and($delivery->last_error)->toContain((string) $status);

        if ($attempt < 5) {
            $delay = $expectedDelays[$attempt - 1];
            expect($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
                ->and($delivery->next_attempt_at)->not->toBeNull();
            expect((int) round(now()->diffInSeconds($delivery->next_attempt_at, false)))->toBe($delay);
        } else {
            expect($delivery->status)->toBe(OutboundDelivery::STATUS_DEAD)
                ->and($delivery->next_attempt_at)->toBeNull();
        }
    }

    $attempts = DeliveryAttempt::where('delivery_id', $delivery->id)->orderBy('attempt')->get();
    expect($attempts)->toHaveCount(5);
    expect($attempts->pluck('status_code')->all())->toBe([$status, $status, $status, $status, $status]);
    expect($attempts->pluck('attempt')->all())->toBe([1, 2, 3, 4, 5]);
    Http::assertSentCount(5);
})->with([
    '408' => [408, [5, 30, 120, 600]],
    '429' => [429, [5, 30, 120, 600]],
    '500' => [500, [5, 30, 120, 600]],
    '503' => [503, [5, 30, 120, 600]],
]);

it('releases the job with the exact outbound backoff delays', function (): void {
    config([
        'webhook-hub.backoff_jitter_percent' => 0,
        'webhook-hub.outbound.backoff' => [5, 30, 120, 600, 1800],
        'webhook-hub.outbound.max_attempts' => 5,
    ]);
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);
    Http::fake(['*' => Http::response('fail', 500)]);

    $delays = [5, 30, 120, 600];
    foreach ($delays as $index => $delay) {
        $job = runSendOutboundWebhookJob($delivery->id);
        $job->assertReleased($delay);
        expect($delivery->fresh()->attempts)->toBe($index + 1);
    }

    $lastJob = runSendOutboundWebhookJob($delivery->id);
    $lastJob->assertNotReleased();
    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_DEAD)
        ->and($delivery->attempts)->toBe(5);
});

it('retries network timeouts and connection failures with backoff', function (): void {
    config(['webhook-hub.backoff_jitter_percent' => 0]);
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);

    Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out')]);

    $job = runSendOutboundWebhookJob($delivery->id);
    $job->assertReleased(5);

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_response_code)->toBeNull()
        ->and($delivery->last_error)->toContain('timed out')
        ->and($delivery->next_attempt_at)->not->toBeNull();

    $attempt = DeliveryAttempt::where('delivery_id', $delivery->id)->firstOrFail();
    expect($attempt->status_code)->toBeNull()
        ->and($attempt->error)->toContain('timed out')
        ->and($attempt->finished_at)->not->toBeNull();
});

it('treats an exception thrown by the HTTP client as a retryable network failure', function (): void {
    config(['webhook-hub.backoff_jitter_percent' => 0]);
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);

    Http::fake(function (): never {
        throw new ConnectionException('Simulated timeout');
    });

    $job = runSendOutboundWebhookJob($delivery->id);
    $job->assertReleased(5);

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_error)->toContain('Simulated timeout');
});

it('configures outbound HTTP timeouts and disables redirects', function (): void {
    config([
        'webhook-hub.outbound.connect_timeout_seconds' => 3,
        'webhook-hub.outbound.timeout_seconds' => 5,
    ]);

    $config = app(OutboundWebhookSender::class)->clientConfiguration();

    expect($config)->toBe([
        'connect_timeout' => 3.0,
        'timeout' => 5.0,
        'allow_redirects' => false,
    ]);
});

it('redrives a dead delivery, resets state, audits and delivers after recipient recovers', function (): void {
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint, [
        'status' => OutboundDelivery::STATUS_DEAD,
        'attempts' => 5,
        'last_error' => 'HTTP 500',
        'last_response_code' => 500,
        'next_attempt_at' => now()->addMinutes(5),
        'delivered_at' => null,
    ]);

    app(RedriveDelivery::class)->handle($delivery, 'tenant', $endpoint->tenant_id);

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(0)
        ->and($delivery->last_error)->toBeNull()
        ->and($delivery->last_response_code)->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull()
        ->and($delivery->delivered_at)->toBeNull();

    Queue::assertPushed(SendOutboundWebhook::class, 1);
    Queue::assertPushed(SendOutboundWebhook::class, fn (SendOutboundWebhook $job): bool => $job->deliveryId === $delivery->id && $job->queue === 'webhooks-out');

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'delivery.redrive')->firstOrFail();
    expect($audit->tenant_id)->toBe($endpoint->tenant_id)
        ->and($audit->subject_type)->toBe(OutboundDelivery::class)
        ->and($audit->subject_id)->toBe($delivery->id)
        ->and($audit->actor_type)->toBe('tenant')
        ->and($audit->actor_id)->toBe($endpoint->tenant_id)
        ->and($audit->meta)->toBe(['previous_status' => 'dead', 'endpoint_id' => $endpoint->id]);

    Http::fake(['*' => Http::response('ok', 200)]);
    runSendOutboundWebhookJob($delivery->id);

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_DELIVERED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->delivered_at)->not->toBeNull();
});

it('blocks an endpoint resolving to a private address before sending and marks it failed without retries', function (string $url): void {
    Queue::fake();
    Http::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint);

    // Simulate DNS rebinding / manual DB change after the endpoint was created.
    OutboundEndpoint::withoutGlobalScope('tenant')->whereKey($endpoint->id)->update(['url' => $url]);

    $job = runSendOutboundWebhookJob($delivery->id);
    $job->assertNotReleased();

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_FAILED)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->last_response_code)->toBeNull()
        ->and($delivery->last_error)->not->toBeNull()
        ->and($delivery->next_attempt_at)->toBeNull();

    $attempt = DeliveryAttempt::where('delivery_id', $delivery->id)->firstOrFail();
    expect($attempt->status_code)->toBeNull()
        ->and($attempt->error)->not->toBeNull();

    Http::assertNothingSent();
    expect($endpoint->fresh()->consecutive_failures)->toBe(0);
})->with([
    'loopback' => ['http://127.0.0.1:8080/webhook'],
    'private 10/8' => ['http://10.1.2.3/webhook'],
    'private 172.16/12' => ['http://172.16.0.10/webhook'],
    'private 192.168/16' => ['http://192.168.1.20/webhook'],
    'cloud metadata' => ['http://169.254.169.254/latest/meta-data'],
    'file scheme' => ['file:///etc/passwd'],
]);

it('marks a delivery failed when the endpoint is inactive', function (): void {
    Queue::fake();
    Http::fake();
    $endpoint = outboundEndpoint(['active' => false]);
    $delivery = outboundDelivery($endpoint);

    $job = runSendOutboundWebhookJob($delivery->id);
    $job->assertNotReleased();

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_FAILED)
        ->and($delivery->last_error)->toContain('inactive')
        ->and($delivery->attempts)->toBe(0);

    Http::assertNothingSent();
});

it('ignores missing, terminal and exhausted deliveries safely', function (): void {
    Queue::fake();
    $endpoint = outboundEndpoint();
    $delivered = outboundDelivery($endpoint, ['status' => OutboundDelivery::STATUS_DELIVERED, 'attempts' => 1]);
    $failed = outboundDelivery($endpoint, ['status' => OutboundDelivery::STATUS_FAILED, 'attempts' => 1]);
    $exhausted = outboundDelivery($endpoint, ['status' => OutboundDelivery::STATUS_PENDING, 'attempts' => 5]);

    Http::fake();

    runSendOutboundWebhookJob($delivered->id)->assertNotReleased();
    runSendOutboundWebhookJob($failed->id)->assertNotReleased();
    runSendOutboundWebhookJob($exhausted->id)->assertNotReleased();
    runSendOutboundWebhookJob(999_999)->assertNotReleased();

    expect($delivered->fresh()->status)->toBe(OutboundDelivery::STATUS_DELIVERED)
        ->and($failed->fresh()->status)->toBe(OutboundDelivery::STATUS_FAILED)
        ->and($exhausted->fresh()->status)->toBe(OutboundDelivery::STATUS_DEAD);

    Http::assertNothingSent();
});

it('handles failed job callback by returning unfinished delivery to pending', function (): void {
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint, ['status' => OutboundDelivery::STATUS_DELIVERING, 'attempts' => 1]);

    (new SendOutboundWebhook($delivery->id))->failed(new RuntimeException('Worker crashed'));

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->last_error)->toBe('Worker crashed')
        ->and($delivery->next_attempt_at)->not->toBeNull();
});

it('moves to dead immediately if invoked when attempts are already exhausted', function (): void {
    Queue::fake();
    Http::fake();
    $endpoint = outboundEndpoint();
    $delivery = outboundDelivery($endpoint, ['status' => OutboundDelivery::STATUS_PENDING, 'attempts' => 5]);

    runSendOutboundWebhookJob($delivery->id);

    expect($delivery->fresh()->status)->toBe(OutboundDelivery::STATUS_DEAD);
    Http::assertNothingSent();
});
