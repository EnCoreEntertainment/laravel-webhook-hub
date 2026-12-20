<?php

declare(strict_types=1);

use App\Jobs\ProcessWebhookEvent;
use App\Models\Order;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

afterEach(function (): void {
    Carbon::setTestNow();
});

function inboundSource(array $attributes = []): WebhookSource
{
    $tenant = Tenant::factory()->create();

    return WebhookSource::factory()->create([
        'tenant_id' => $tenant->id,
        'secret_encrypted' => 'test-inbound-secret',
        ...$attributes,
    ]);
}

it('accepts a correctly signed webhook with 202, stores the event and queues processing after commit', function (): void {
    $source = inboundSource();
    $payload = orderPaidPayload('order-100');
    Queue::fake();

    $response = postSignedWebhook($this, $source, $payload);

    $response->assertStatus(202)
        ->assertJsonPath('status', 'accepted')
        ->assertJsonStructure(['status', 'event_id']);

    $eventId = (int) $response->json('event_id');
    $event = WebhookEvent::withoutGlobalScope('tenant')->findOrFail($eventId);

    expect($event->tenant_id)->toBe($source->tenant_id)
        ->and($event->source_id)->toBe($source->id)
        ->and($event->external_id)->toBe('order-100')
        ->and($event->event_type)->toBe('order.paid')
        ->and($event->status)->toBe(WebhookEvent::STATUS_QUEUED)
        ->and($event->attempts)->toBe(0)
        ->and($event->signature_valid)->toBeTrue()
        ->and($event->payload)->toBe($payload)
        ->and($event->raw_size)->toBe(strlen((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

    Queue::assertPushed(ProcessWebhookEvent::class, 1);
    Queue::assertPushed(ProcessWebhookEvent::class, function (ProcessWebhookEvent $job) use ($eventId): bool {
        return $job->eventId === $eventId && $job->queue === 'webhooks-in';
    });

    // Response 202 does not wait for handler execution: no order exists yet.
    expect(Order::withoutGlobalScope('tenant')->count())->toBe(0);
});

it('accepts a hex signature without the sha256 prefix and stores the incoming request id', function (): void {
    $source = inboundSource();
    $timestamp = now()->timestamp;
    $payload = orderPaidPayload('order-hex');
    $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $hex = hash_hmac('sha256', $timestamp.'.'.$rawBody, $source->secret_encrypted);
    Queue::fake();

    $response = postSignedWebhook(
        $this,
        $source,
        $payload,
        timestamp: $timestamp,
        signature: $hex,
        rawBody: $rawBody,
    );

    $response->assertStatus(202)
        ->assertHeader('X-Request-Id');

    $requestId = $response->headers->get('X-Request-Id');
    expect($requestId)->toBeString()->not->toBeEmpty();

    $event = WebhookEvent::withoutGlobalScope('tenant')->firstOrFail();
    expect($event->request_id)->toBe($requestId);
});

it('uses a client supplied X-Request-Id when it is safe', function (): void {
    $source = inboundSource();
    $payload = orderPaidPayload('order-request-id');
    $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp = now()->timestamp;
    Queue::fake();

    $response = $this->call('POST', '/webhooks/'.$source->slug, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_REQUEST_ID' => 'client-req-123',
        'HTTP_X_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SIGNATURE' => signWebhookBody($source->secret_encrypted, $timestamp, $rawBody),
    ], $rawBody);

    $response->assertStatus(202)->assertHeader('X-Request-Id', 'client-req-123');

    $event = WebhookEvent::withoutGlobalScope('tenant')->firstOrFail();
    expect($event->request_id)->toBe('client-req-123');
});

it('rejects invalid signatures, missing signatures and tampered bodies with 401', function (): void {
    $source = inboundSource();
    $payload = orderPaidPayload('order-bad-sig');
    Queue::fake();

    postSignedWebhook($this, $source, $payload, signature: 'sha256='.str_repeat('0', 64))
        ->assertStatus(401)
        ->assertJsonPath('message', 'Invalid signature.');

    postSignedWebhook($this, $source, $payload, includeSignature: false)
        ->assertStatus(401);

    $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
    $timestamp = now()->timestamp;
    $signature = signWebhookBody($source->secret_encrypted, $timestamp, $rawBody);

    postSignedWebhook($this, $source, $payload, timestamp: $timestamp, signature: $signature, rawBody: $rawBody.' ')
        ->assertStatus(401);

    postSignedWebhook($this, $source, $payload, signature: 'not-a-valid-signature')
        ->assertStatus(401);

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('rejects missing and expired timestamps with 401 and accepts the exact tolerance boundary', function (): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    $source = inboundSource();
    $now = now()->timestamp;
    Queue::fake();

    postSignedWebhook($this, $source, orderPaidPayload('order-no-ts'), includeTimestamp: false)
        ->assertStatus(401);

    postSignedWebhook($this, $source, orderPaidPayload('order-expired-old'), timestamp: $now - 301)
        ->assertStatus(401);

    postSignedWebhook($this, $source, orderPaidPayload('order-expired-future'), timestamp: $now + 301)
        ->assertStatus(401);

    postSignedWebhook($this, $source, orderPaidPayload('order-boundary-old'), timestamp: $now - 300)
        ->assertStatus(202);

    postSignedWebhook($this, $source, orderPaidPayload('order-boundary-future'), timestamp: $now + 300)
        ->assertStatus(202);

    postSignedWebhook($this, $source, orderPaidPayload('order-just-outside'), timestamp: $now - 301)
        ->assertStatus(401);

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(2);
    Queue::assertPushed(ProcessWebhookEvent::class, 2);
});

it('returns 404 for unknown and inactive sources', function (): void {
    $inactive = inboundSource(['slug' => 'inactive-source', 'active' => false]);
    Queue::fake();

    postSignedWebhook($this, $inactive, orderPaidPayload('order-inactive'))
        ->assertStatus(404);

    $active = inboundSource(['slug' => 'active-source']);

    $this->call('POST', '/webhooks/does-not-exist', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_TIMESTAMP' => (string) now()->timestamp,
        'HTTP_SIGNATURE' => 'anything',
    ], '{}')->assertStatus(404);

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(0);
    Queue::assertNothingPushed();
    expect($active)->not->toBeNull();
});

it('returns 422 when required fields are missing or have invalid types', function (array $payload, string $field): void {
    $source = inboundSource();

    postSignedWebhook($this, $source, $payload)
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors'])
        ->assertJsonValidationErrors([$field], 'errors');

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(0);
})->with([
    'missing external_id' => [['type' => 'order.paid', 'data' => ['amount_minor' => 100]], 'external_id'],
    'missing type' => [['external_id' => 'x1', 'data' => ['amount_minor' => 100]], 'type'],
    'missing data' => [['external_id' => 'x2', 'type' => 'order.paid'], 'data'],
    'external_id too long' => [['external_id' => str_repeat('a', 129), 'type' => 'order.paid', 'data' => ['amount_minor' => 100]], 'external_id'],
    'data is scalar' => [['external_id' => 'x3', 'type' => 'order.paid', 'data' => 'not-an-object'], 'data'],
]);

it('rejects a JSON list as payload and non-object data with 422', function (): void {
    $source = inboundSource();
    Queue::fake();

    postSignedWebhook($this, $source, [], rawBody: '[1,2,3]')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['payload'], 'errors');

    postSignedWebhook($this, $source, [], rawBody: '{"external_id":"x","type":"order.paid","data":[1,2]}')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data'], 'errors');

    Queue::assertNothingPushed();
});

it('returns 400 for invalid JSON even with a valid signature', function (): void {
    $source = inboundSource();
    Queue::fake();

    postSignedWebhook($this, $source, [], rawBody: '{not valid json')
        ->assertStatus(400)
        ->assertJsonPath('message', 'Invalid JSON body.');

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('returns 413 when the raw body exceeds 256 KiB', function (): void {
    $source = inboundSource();
    $payload = orderPaidPayload('order-big');
    $payload['padding'] = str_repeat('x', 300_000);
    $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
    Queue::fake();

    expect(strlen($rawBody))->toBeGreaterThan(262_144);

    postSignedWebhook($this, $source, $payload, rawBody: $rawBody)
        ->assertStatus(413)
        ->assertJsonPath('message', 'Payload too large.');

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('returns 200 duplicate on repeated external_id, stores no new event and dispatches no second job', function (): void {
    $source = inboundSource();
    Queue::fake();

    $first = postSignedWebhook($this, $source, orderPaidPayload('order-dup', 1500));
    $first->assertStatus(202);
    $eventId = (int) $first->json('event_id');

    // Simulate the first event having been processed already: one order exists.
    $job = new ProcessWebhookEvent($eventId);
    app()->call([$job, 'handle']);
    expect(Order::withoutGlobalScope('tenant')->count())->toBe(1);

    $second = postSignedWebhook($this, $source, orderPaidPayload('order-dup', 9999));

    $second->assertStatus(200)
        ->assertExactJson(['status' => 'duplicate']);

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(1)
        ->and(Order::withoutGlobalScope('tenant')->count())->toBe(1)
        ->and(Order::withoutGlobalScope('tenant')->firstOrFail()->amount_minor)->toBe(1500);

    Queue::assertPushed(ProcessWebhookEvent::class, 1);
});

it('treats a concurrent insert conflict as duplicate and keeps a single row', function (): void {
    $source = inboundSource();
    Queue::fake();

    // Pre-existing row that wins the unique(source_id, external_id) race.
    WebhookEvent::withoutGlobalScope('tenant')->create([
        'tenant_id' => $source->tenant_id,
        'source_id' => $source->id,
        'external_id' => 'order-race',
        'event_type' => 'order.paid',
        'payload' => orderPaidPayload('order-race'),
        'raw_size' => 100,
        'signature_valid' => true,
        'status' => WebhookEvent::STATUS_PROCESSED,
        'attempts' => 1,
        'received_at' => now(),
    ]);

    postSignedWebhook($this, $source, orderPaidPayload('order-race'))
        ->assertStatus(200)
        ->assertExactJson(['status' => 'duplicate']);

    expect(WebhookEvent::withoutGlobalScope('tenant')->where('external_id', 'order-race')->count())->toBe(1);
    Queue::assertNothingPushed();

    // The database constraint itself prevents a second row. Wrap the failing
    // insert in a nested transaction (savepoint) so PostgreSQL's outer test
    // transaction is not left aborted.
    expect(fn () => DB::transaction(fn () => DB::table('webhook_events')->insert([
        'tenant_id' => $source->tenant_id,
        'source_id' => $source->id,
        'external_id' => 'order-race',
        'event_type' => 'order.paid',
        'payload' => json_encode(orderPaidPayload('order-race')),
        'raw_size' => 100,
        'signature_valid' => true,
        'status' => 'received',
        'attempts' => 0,
        'received_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(UniqueConstraintViolationException::class);

    expect(WebhookEvent::withoutGlobalScope('tenant')->where('external_id', 'order-race')->count())->toBe(1);
});

it('allows the same external_id on different sources or tenants', function (): void {
    $sourceA = inboundSource();
    $sourceB = inboundSource();
    Queue::fake();

    postSignedWebhook($this, $sourceA, orderPaidPayload('shared-external-id'))->assertStatus(202);
    postSignedWebhook($this, $sourceB, orderPaidPayload('shared-external-id'))->assertStatus(202);

    expect(WebhookEvent::withoutGlobalScope('tenant')->where('external_id', 'shared-external-id')->count())->toBe(2);
    Queue::assertPushed(ProcessWebhookEvent::class, 2);
});

it('does not change the 202 response when processing later fails', function (): void {
    $source = inboundSource();
    Queue::fake();

    $payload = orderPaidPayload('order-bad-handler');
    unset($payload['data']['amount_minor']);

    $response = postSignedWebhook($this, $source, $payload);
    $response->assertStatus(202);

    $job = new ProcessWebhookEvent((int) $response->json('event_id'));
    app()->call([$job, 'handle']);

    $event = WebhookEvent::withoutGlobalScope('tenant')->findOrFail((int) $response->json('event_id'));
    expect($event->status)->toBe(WebhookEvent::STATUS_FAILED)
        ->and($event->last_error)->toContain('amount_minor');
});

it('throttles inbound requests per source with 429 and Retry-After', function (): void {
    config(['webhook-hub.inbound.rate_limit_per_minute' => 2]);
    $source = inboundSource();
    Queue::fake();

    postSignedWebhook($this, $source, orderPaidPayload('rate-1'))
        ->assertStatus(202)
        ->assertHeader('X-RateLimit-Limit', '2')
        ->assertHeader('X-RateLimit-Remaining', '1');

    postSignedWebhook($this, $source, orderPaidPayload('rate-2'))
        ->assertStatus(202)
        ->assertHeader('X-RateLimit-Remaining', '0');

    $third = postSignedWebhook($this, $source, orderPaidPayload('rate-3'));

    $third->assertStatus(429)
        ->assertHeader('Retry-After');

    expect((int) $third->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($third->json('message'))->toBe('Too many requests.');

    expect(WebhookEvent::withoutGlobalScope('tenant')->count())->toBe(2);

    // A different source has its own bucket.
    $other = inboundSource();
    postSignedWebhook($this, $other, orderPaidPayload('rate-other'))->assertStatus(202);
});
