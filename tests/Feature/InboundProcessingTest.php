<?php

declare(strict_types=1);

use App\Actions\RedriveEvent;
use App\Handlers\OrderPaidHandler;
use App\Jobs\ProcessWebhookEvent;
use App\Jobs\SendOutboundWebhook;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use App\Services\Backoff;
use App\Services\WebhookMetrics;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

afterEach(function (): void {
    Carbon::setTestNow();
});

function makeEvent(array $attributes = [], ?Tenant $tenant = null): WebhookEvent
{
    $tenant ??= Tenant::factory()->create();
    $source = WebhookSource::factory()->create([
        'tenant_id' => $tenant->id,
        'secret_encrypted' => 'test-inbound-secret',
    ]);

    $externalId = $attributes['external_id'] ?? 'order-'.uniqid();
    $eventType = $attributes['event_type'] ?? 'order.paid';
    $payload = $attributes['payload'] ?? orderPaidPayload($externalId, 2500);

    return WebhookEvent::withoutGlobalScope('tenant')->create([
        'tenant_id' => $tenant->id,
        'source_id' => $source->id,
        'external_id' => $externalId,
        'event_type' => $eventType,
        'payload' => $payload,
        'raw_size' => strlen((string) json_encode($payload)),
        'signature_valid' => true,
        'status' => WebhookEvent::STATUS_QUEUED,
        'attempts' => 0,
        'last_error' => null,
        'received_at' => now(),
        'processed_at' => null,
        ...array_diff_key($attributes, array_flip(['external_id', 'event_type', 'payload'])),
    ]);
}

function runProcessWebhookJob(int $eventId): ProcessWebhookEvent
{
    $job = new ProcessWebhookEvent($eventId);
    $job->withFakeQueueInteractions();
    $job->handle(
        app(OrderPaidHandler::class),
        app(Backoff::class),
        app(WebhookMetrics::class),
    );

    return $job;
}

it('processes order.paid idempotently, creates one order and dispatches subscribed outbound deliveries', function (): void {
    config(['webhook-hub.backoff_jitter_percent' => 0]);
    Queue::fake();

    $tenant = Tenant::factory()->create();
    $event = makeEvent(['external_id' => 'order-777', 'payload' => orderPaidPayload('order-777', 4200, '2026-12-19T10:00:00+00:00')], $tenant);

    $endpointA = OutboundEndpoint::factory()->create([
        'tenant_id' => $tenant->id,
        'url' => 'https://93.184.216.34/hook-a',
        'events' => ['order.paid'],
        'active' => true,
    ]);
    $endpointInactive = OutboundEndpoint::factory()->inactive()->create([
        'tenant_id' => $tenant->id,
        'url' => 'https://93.184.216.34/hook-inactive',
        'events' => ['order.paid'],
    ]);
    $endpointOtherEvent = OutboundEndpoint::factory()->create([
        'tenant_id' => $tenant->id,
        'url' => 'https://93.184.216.34/hook-other',
        'events' => ['order.refunded'],
        'active' => true,
    ]);
    $otherTenant = Tenant::factory()->create();
    OutboundEndpoint::factory()->create([
        'tenant_id' => $otherTenant->id,
        'url' => 'https://93.184.216.34/hook-foreign',
        'events' => ['order.paid'],
        'active' => true,
    ]);

    $job = runProcessWebhookJob($event->id);

    $job->assertNotReleased();

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and($event->attempts)->toBe(1)
        ->and($event->last_error)->toBeNull()
        ->and($event->processed_at)->not->toBeNull();

    $orders = Order::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->get();
    expect($orders)->toHaveCount(1);
    $order = $orders->first();
    expect($order->external_id)->toBe('order-777')
        ->and($order->status)->toBe('paid')
        ->and($order->amount_minor)->toBe(4200)
        ->and($order->paid_at?->toIso8601String())->toBe('2026-12-19T10:00:00+00:00');

    $deliveries = OutboundDelivery::withoutGlobalScope('tenant')->get();
    expect($deliveries)->toHaveCount(1);
    $delivery = $deliveries->first();
    expect($delivery->tenant_id)->toBe($tenant->id)
        ->and($delivery->endpoint_id)->toBe($endpointA->id)
        ->and($delivery->webhook_event_id)->toBe($event->id)
        ->and($delivery->event_type)->toBe('order.paid')
        ->and($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(0)
        ->and(Str::isUuid($delivery->webhook_id))->toBeTrue();

    expect($delivery->payload)->toMatchArray([
        'id' => $delivery->webhook_id,
        'type' => 'order.paid',
        'data' => [
            'external_id' => 'order-777',
            'status' => 'paid',
            'amount_minor' => 4200,
            'paid_at' => '2026-12-19T10:00:00+00:00',
        ],
    ]);
    expect($delivery->payload['occurred_at'])->toBeString();

    Queue::assertPushed(SendOutboundWebhook::class, 1);
    Queue::assertPushed(SendOutboundWebhook::class, fn (SendOutboundWebhook $job): bool => $job->deliveryId === $delivery->id && $job->queue === 'webhooks-out');
    expect($endpointInactive->id)->not->toBe($delivery->endpoint_id)
        ->and($endpointOtherEvent->id)->not->toBe($delivery->endpoint_id)
        ->and($endpointA->id)->toBe($delivery->endpoint_id);
});

it('updates an existing order for the same external_id instead of duplicating it', function (): void {
    Queue::fake();
    $tenant = Tenant::factory()->create();
    $existing = Order::withoutGlobalScope('tenant')->create([
        'tenant_id' => $tenant->id,
        'external_id' => 'order-existing',
        'status' => 'pending',
        'amount_minor' => 100,
        'paid_at' => null,
    ]);

    $event = makeEvent(['external_id' => 'order-existing', 'payload' => orderPaidPayload('order-existing', 9900)], $tenant);
    runProcessWebhookJob($event->id);

    $orders = Order::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->get();
    expect($orders)->toHaveCount(1)
        ->and($orders->first()->id)->toBe($existing->id)
        ->and($orders->first()->status)->toBe('paid')
        ->and($orders->first()->amount_minor)->toBe(9900);
});

it('marks an unknown event type as ignored without failing', function (): void {
    Queue::fake();
    $event = makeEvent(['event_type' => 'customer.created', 'payload' => ['external_id' => 'c-1', 'type' => 'customer.created', 'data' => ['name' => 'Test']]]);

    $job = runProcessWebhookJob($event->id);

    $job->assertNotReleased();
    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and($event->attempts)->toBe(1)
        ->and($event->last_error)->toBeNull()
        ->and($event->processed_at)->not->toBeNull();

    expect(Order::withoutGlobalScope('tenant')->count())->toBe(0)
        ->and(OutboundDelivery::withoutGlobalScope('tenant')->count())->toBe(0);
});

it('retries failed processing with the configured backoff and moves the event to DLQ after 5 attempts', function (): void {
    config([
        'webhook-hub.backoff_jitter_percent' => 0,
        'webhook-hub.inbound.backoff' => [10, 30, 60, 180, 600],
        'webhook-hub.inbound.max_attempts' => 5,
    ]);
    Queue::fake();

    $payload = orderPaidPayload('order-failing');
    unset($payload['data']['amount_minor']);
    $event = makeEvent(['external_id' => 'order-failing', 'payload' => $payload]);

    $expectedDelays = [1 => 10, 2 => 30, 3 => 60, 4 => 180];

    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $job = runProcessWebhookJob($event->id);
        $event->refresh();

        expect($event->status)->toBe(WebhookEvent::STATUS_FAILED)
            ->and($event->attempts)->toBe($attempt)
            ->and($event->last_error)->toContain('amount_minor')
            ->and($event->processed_at)->toBeNull();

        if ($attempt < 5) {
            $job->assertReleased($expectedDelays[$attempt]);
        } else {
            $job->assertNotReleased();
        }
    }

    expect(Order::withoutGlobalScope('tenant')->count())->toBe(0);
});

it('ignores reprocessing of terminal events and safely handles missing events', function (): void {
    Queue::fake();
    $processed = makeEvent(['status' => WebhookEvent::STATUS_PROCESSED, 'attempts' => 1]);
    $ignored = makeEvent(['status' => WebhookEvent::STATUS_IGNORED, 'attempts' => 1, 'event_type' => 'unknown']);

    $job1 = runProcessWebhookJob($processed->id);
    $job1->assertNotReleased();
    $job2 = runProcessWebhookJob($ignored->id);
    $job2->assertNotReleased();

    $processed->refresh();
    $ignored->refresh();
    expect($processed->attempts)->toBe(1)->and($processed->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and($ignored->attempts)->toBe(1)->and($ignored->status)->toBe(WebhookEvent::STATUS_IGNORED);

    // Unknown event id is a no-op.
    runProcessWebhookJob(999_999);
    expect(true)->toBeTrue();
});

it('redrives a failed event, resets attempts, audits the action and reprocesses without duplicating side effects', function (): void {
    Queue::fake();
    $tenant = Tenant::factory()->create();
    $event = makeEvent([
        'external_id' => 'order-redrive',
        'status' => WebhookEvent::STATUS_FAILED,
        'attempts' => 5,
        'last_error' => 'boom',
    ], $tenant);
    // Seed existing order and delivery to prove idempotency on redrive.
    $existingOrder = Order::withoutGlobalScope('tenant')->create([
        'tenant_id' => $tenant->id,
        'external_id' => 'order-redrive',
        'status' => 'paid',
        'amount_minor' => 2500,
        'paid_at' => now(),
    ]);
    $endpoint = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id, 'events' => ['order.paid']]);
    $existingDelivery = OutboundDelivery::factory()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
        'webhook_event_id' => $event->id,
        'status' => OutboundDelivery::STATUS_DELIVERED,
        'attempts' => 1,
    ]);

    app(RedriveEvent::class)->handle($event, 'system', null);

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_QUEUED)
        ->and($event->attempts)->toBe(0)
        ->and($event->last_error)->toBeNull()
        ->and($event->processed_at)->toBeNull();

    Queue::assertPushed(ProcessWebhookEvent::class, 1);
    Queue::assertPushed(ProcessWebhookEvent::class, fn (ProcessWebhookEvent $job): bool => $job->eventId === $event->id);

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'event.redrive')->firstOrFail();
    expect($audit->tenant_id)->toBe($tenant->id)
        ->and($audit->subject_type)->toBe(WebhookEvent::class)
        ->and($audit->subject_id)->toBe($event->id)
        ->and($audit->actor_type)->toBe('system')
        ->and($audit->meta)->toBe(['previous_status' => 'failed']);

    // Process after redrive: order updated in place, no new order/delivery.
    runProcessWebhookJob($event->id);
    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_PROCESSED)
        ->and($event->attempts)->toBe(1);

    expect(Order::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(Order::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->firstOrFail()->id)->toBe($existingOrder->id)
        ->and(OutboundDelivery::withoutGlobalScope('tenant')->where('webhook_event_id', $event->id)->count())->toBe(1)
        ->and(OutboundDelivery::withoutGlobalScope('tenant')->findOrFail($existingDelivery->id)->status)->toBe(OutboundDelivery::STATUS_DELIVERED);

    // Redrive again: still no duplicate order or delivery and no new outbound jobs.
    app(RedriveEvent::class)->handle($event->fresh(), 'system', null);
    runProcessWebhookJob($event->id);

    expect(Order::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(OutboundDelivery::withoutGlobalScope('tenant')->where('webhook_event_id', $event->id)->count())->toBe(1);

    Queue::assertPushed(SendOutboundWebhook::class, 0);
    expect(AuditLog::withoutGlobalScope('tenant')->where('action', 'event.redrive')->count())->toBe(2);
});

it('fails processing when order.paid payload is invalid or paid_at cannot be parsed', function (array $data): void {
    Queue::fake();
    $payload = ['external_id' => 'order-invalid', 'type' => 'order.paid', 'data' => $data];
    $event = makeEvent(['external_id' => 'order-invalid', 'payload' => $payload]);

    $job = runProcessWebhookJob($event->id);
    $job->assertReleased(10);
    $event->refresh();

    expect($event->status)->toBe(WebhookEvent::STATUS_FAILED)
        ->and($event->attempts)->toBe(1)
        ->and(Order::withoutGlobalScope('tenant')->count())->toBe(0);
})->with([
    'missing amount_minor' => [['paid_at' => '2026-12-19T10:00:00+00:00']],
    'negative amount_major' => [['amount_minor' => -5]],
    'non-numeric amount' => [['amount_minor' => 'abc']],
    'invalid paid_at' => [['amount_minor' => 100, 'paid_at' => 'not-a-date']],
    'non-string paid_at' => [['amount_minor' => 100, 'paid_at' => 12345]],
]);

it('handles job failed callback by marking unfinished events failed', function (): void {
    $event = makeEvent(['status' => WebhookEvent::STATUS_PROCESSING, 'attempts' => 1]);

    (new ProcessWebhookEvent($event->id))->failed(new RuntimeException('Worker crashed'));

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_FAILED)
        ->and($event->last_error)->toBe('Worker crashed');

    $processed = makeEvent(['status' => WebhookEvent::STATUS_PROCESSED, 'attempts' => 1]);
    (new ProcessWebhookEvent($processed->id))->failed(new RuntimeException('ignored'));
    expect($processed->fresh()->status)->toBe(WebhookEvent::STATUS_PROCESSED);
});

it('does not process a DLQ event again when attempts are already exhausted', function (): void {
    Queue::fake();
    $event = makeEvent(['status' => WebhookEvent::STATUS_FAILED, 'attempts' => 5, 'last_error' => 'done']);

    $job = runProcessWebhookJob($event->id);

    $job->assertNotReleased();
    expect($event->fresh()->status)->toBe(WebhookEvent::STATUS_FAILED)
        ->and($event->fresh()->attempts)->toBe(5);
});

it('sets explicit queue and timeout configuration on inbound jobs', function (): void {
    $job = new ProcessWebhookEvent(1);

    expect($job->queue)->toBe('webhooks-in')
        ->and($job->tries)->toBe(0)
        ->and($job->timeout)->toBe(30);
    expect(DB::getDriverName())->toBe('pgsql');
});
