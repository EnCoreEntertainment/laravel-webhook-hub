<?php

declare(strict_types=1);

use App\Jobs\ProcessWebhookEvent;
use App\Jobs\SendOutboundWebhook;
use App\Models\AuditLog;
use App\Models\DeliveryAttempt;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{tenant: Tenant, source: WebhookSource, token: string}
 */
function apiTenant(string $name, string $slug): array
{
    $tenant = Tenant::factory()->create(['name' => $name]);
    $source = WebhookSource::factory()->create([
        'tenant_id' => $tenant->id,
        'slug' => $slug,
        'secret_encrypted' => 'inbound-secret-'.$slug,
    ]);

    return ['tenant' => $tenant, 'source' => $source, 'token' => apiToken($tenant)];
}

function apiEvent(Tenant $tenant, WebhookSource $source, array $attributes = []): WebhookEvent
{
    $externalId = $attributes['external_id'] ?? 'order-'.uniqid();

    return WebhookEvent::withoutGlobalScope('tenant')->create([
        'tenant_id' => $tenant->id,
        'source_id' => $source->id,
        'external_id' => $externalId,
        'event_type' => 'order.paid',
        'payload' => orderPaidPayload($externalId),
        'raw_size' => 120,
        'signature_valid' => true,
        'status' => WebhookEvent::STATUS_PROCESSED,
        'attempts' => 1,
        'request_id' => 'req-'.$externalId,
        'received_at' => now()->subHour(),
        'processed_at' => now()->subHour(),
        ...$attributes,
    ]);
}

function apiDelivery(OutboundEndpoint $endpoint, array $attributes = []): OutboundDelivery
{
    return OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        ...$attributes,
    ]);
}

it('requires a Sanctum bearer token for every API endpoint', function (string $method, string $uri): void {
    $this->json($method, $uri)
        ->assertStatus(401)
        ->assertJsonPath('message', 'Unauthenticated.');
})->with([
    ['GET', '/api/events'],
    ['GET', '/api/events/1'],
    ['POST', '/api/events/1/redrive'],
    ['GET', '/api/deliveries'],
    ['POST', '/api/deliveries/1/redrive'],
    ['GET', '/api/endpoints'],
    ['POST', '/api/endpoints'],
    ['DELETE', '/api/endpoints/1'],
    ['GET', '/api/audit'],
]);

it('lists, filters, shows and exports only the authenticated tenant events', function (): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $b = apiTenant('Tenant B', 'tenant-b');

    $ownProcessed = apiEvent($a['tenant'], $a['source'], [
        'external_id' => 'a-processed',
        'event_type' => 'order.paid',
        'status' => WebhookEvent::STATUS_PROCESSED,
        'received_at' => now()->subDays(2),
    ]);
    $ownFailed = apiEvent($a['tenant'], $a['source'], [
        'external_id' => 'a-failed',
        'event_type' => 'order.refunded',
        'status' => WebhookEvent::STATUS_FAILED,
        'received_at' => now()->subDay(),
    ]);
    $foreign = apiEvent($b['tenant'], $b['source'], ['external_id' => 'b-event']);
    $headers = authHeaders($a['token']);

    $all = $this->getJson('/api/events', $headers)->assertOk();
    $all->assertJsonStructure([
        'data' => [['id', 'source_id', 'external_id', 'event_type', 'status', 'attempts', 'last_error', 'request_id', 'payload', 'received_at', 'processed_at', 'created_at']],
        'links' => ['first', 'last', 'prev', 'next'],
        'meta' => ['current_page', 'from', 'last_page', 'per_page', 'to', 'total'],
    ]);
    expect($all->json('meta.total'))->toBe(2)
        ->and(collect($all->json('data'))->pluck('id')->all())->toContain($ownProcessed->id, $ownFailed->id)
        ->and(collect($all->json('data'))->pluck('id')->all())->not->toContain($foreign->id);

    expect($this->getJson('/api/events?status=failed', $headers)->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/events?status=failed', $headers)->json('data.0.id'))->toBe($ownFailed->id);

    expect($this->getJson('/api/events?type=order.refunded', $headers)->json('meta.total'))->toBe(1)
        ->and($this->getJson('/api/events?type=order.refunded', $headers)->json('data.0.id'))->toBe($ownFailed->id);

    $filteredFrom = $this->getJson('/api/events?from='.urlencode(now()->subHours(36)->toIso8601String()), $headers);
    expect($filteredFrom->json('meta.total'))->toBe(1)
        ->and($filteredFrom->json('data.0.id'))->toBe($ownFailed->id);

    $filteredTo = $this->getJson('/api/events?to='.urlencode(now()->subDays(1)->subHour()->toIso8601String()), $headers);
    expect($filteredTo->json('meta.total'))->toBe(1)
        ->and($filteredTo->json('data.0.id'))->toBe($ownProcessed->id);

    $paged = $this->getJson('/api/events?per_page=1&page=2', $headers);
    expect($paged->json('meta.per_page'))->toBe(1)
        ->and($paged->json('meta.current_page'))->toBe(2)
        ->and($paged->json('data'))->toHaveCount(1);

    expect($this->getJson('/api/events?per_page=0', $headers)->json('meta.per_page'))->toBe(15)
        ->and($this->getJson('/api/events?per_page=1000', $headers)->json('meta.per_page'))->toBe(100);

    $show = $this->getJson('/api/events/'.$ownProcessed->id, $headers)->assertOk();
    $show->assertJsonPath('data.id', $ownProcessed->id)
        ->assertJsonPath('data.external_id', 'a-processed')
        ->assertJsonPath('data.request_id', 'req-a-processed')
        ->assertJsonPath('data.payload.external_id', 'a-processed');

    $this->getJson('/api/events/'.$foreign->id, $headers)->assertStatus(404);

    $export = $this->getJson('/api/events/'.$ownProcessed->id.'/export', $headers)->assertOk();
    $export->assertHeader('Content-Disposition', 'attachment; filename="event-'.$ownProcessed->id.'.json"')
        ->assertJsonPath('data.id', $ownProcessed->id)
        ->assertJsonPath('data.external_id', 'a-processed');
    $this->getJson('/api/events/'.$foreign->id.'/export', $headers)->assertStatus(404);
});

it('redrives events through the API, writes an audit record and returns 404 for foreign events', function (): void {
    Queue::fake();
    $a = apiTenant('Tenant A', 'tenant-a');
    $b = apiTenant('Tenant B', 'tenant-b');
    $event = apiEvent($a['tenant'], $a['source'], [
        'external_id' => 'a-failed-redrive',
        'status' => WebhookEvent::STATUS_FAILED,
        'attempts' => 5,
        'last_error' => 'boom',
    ]);
    $foreign = apiEvent($b['tenant'], $b['source'], [
        'status' => WebhookEvent::STATUS_FAILED,
        'attempts' => 5,
    ]);
    $headers = authHeaders($a['token']);

    $this->postJson('/api/events/'.$event->id.'/redrive', [], $headers)
        ->assertStatus(202)
        ->assertExactJson(['status' => 'queued', 'event_id' => (string) $event->id]);

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_QUEUED)
        ->and($event->attempts)->toBe(0)
        ->and($event->last_error)->toBeNull()
        ->and($event->processed_at)->toBeNull();

    Queue::assertPushed(ProcessWebhookEvent::class, 1);
    Queue::assertPushed(ProcessWebhookEvent::class, fn (ProcessWebhookEvent $job): bool => $job->eventId === $event->id);

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'event.redrive')->firstOrFail();
    expect($audit->tenant_id)->toBe($a['tenant']->id)
        ->and($audit->actor_type)->toBe('tenant')
        ->and($audit->actor_id)->toBe($a['tenant']->id)
        ->and($audit->subject_type)->toBe(WebhookEvent::class)
        ->and($audit->subject_id)->toBe($event->id)
        ->and($audit->meta)->toBe(['previous_status' => 'failed']);

    $this->postJson('/api/events/'.$foreign->id.'/redrive', [], $headers)->assertStatus(404);
    Queue::assertPushed(ProcessWebhookEvent::class, 1);
    expect(AuditLog::withoutGlobalScope('tenant')->where('action', 'event.redrive')->count())->toBe(1)
        ->and($foreign->fresh()->attempts)->toBe(5);
});

it('lists, filters, shows with attempt history and redrives deliveries scoped to the tenant', function (): void {
    Queue::fake();
    $a = apiTenant('Tenant A', 'tenant-a');
    $b = apiTenant('Tenant B', 'tenant-b');

    $endpointA = OutboundEndpoint::factory()->create(['tenant_id' => $a['tenant']->id, 'url' => 'https://93.184.216.34/a']);
    $endpointA2 = OutboundEndpoint::factory()->create(['tenant_id' => $a['tenant']->id, 'url' => 'https://93.184.216.34/a2']);
    $endpointB = OutboundEndpoint::factory()->create(['tenant_id' => $b['tenant']->id, 'url' => 'https://93.184.216.34/b']);

    $dead = apiDelivery($endpointA, ['status' => OutboundDelivery::STATUS_DEAD, 'attempts' => 5, 'last_error' => 'HTTP 500']);
    $other = apiDelivery($endpointA2, ['status' => OutboundDelivery::STATUS_DELIVERED, 'attempts' => 1]);
    $foreign = apiDelivery($endpointB, ['status' => OutboundDelivery::STATUS_FAILED, 'attempts' => 1]);
    $attempts = collect([
        DeliveryAttempt::factory()->create(['delivery_id' => $dead->id, 'attempt' => 1, 'status_code' => 500, 'error' => 'HTTP 500', 'started_at' => now()->subMinute(), 'finished_at' => now()->subMinute()]),
        DeliveryAttempt::factory()->create(['delivery_id' => $dead->id, 'attempt' => 2, 'status_code' => 500, 'error' => 'HTTP 500', 'started_at' => now(), 'finished_at' => now()]),
    ]);

    $headers = authHeaders($a['token']);

    $list = $this->getJson('/api/deliveries', $headers)->assertOk();
    $list->assertJsonStructure([
        'data' => [['id', 'endpoint_id', 'webhook_event_id', 'event_type', 'webhook_id', 'status', 'attempts', 'next_attempt_at', 'last_response_code', 'last_error', 'delivered_at', 'payload', 'created_at']],
        'meta' => ['current_page', 'per_page', 'total'],
        'links',
    ]);
    expect($list->json('meta.total'))->toBe(2)
        ->and(collect($list->json('data'))->pluck('id')->all())->toContain($dead->id, $other->id)
        ->and(collect($list->json('data'))->pluck('id')->all())->not->toContain($foreign->id);

    $byStatus = $this->getJson('/api/deliveries?status=dead', $headers);
    expect($byStatus->json('meta.total'))->toBe(1)
        ->and($byStatus->json('data.0.id'))->toBe($dead->id);

    $byEndpoint = $this->getJson('/api/deliveries?endpoint_id='.$endpointA->id, $headers);
    expect($byEndpoint->json('meta.total'))->toBe(1)
        ->and($byEndpoint->json('data.0.id'))->toBe($dead->id);

    $foreignFilter = $this->getJson('/api/deliveries?endpoint_id='.$endpointB->id, $headers);
    expect($foreignFilter->json('meta.total'))->toBe(0)
        ->and($foreignFilter->json('data'))->toBe([]);

    $show = $this->getJson('/api/deliveries/'.$dead->id, $headers)->assertOk();
    $show->assertJsonPath('data.id', $dead->id)
        ->assertJsonCount(2, 'data.attempt_history')
        ->assertJsonPath('data.attempt_history.0.attempt', 1)
        ->assertJsonPath('data.attempt_history.1.status_code', 500);

    $this->getJson('/api/deliveries/'.$foreign->id, $headers)->assertStatus(404);

    $this->postJson('/api/deliveries/'.$dead->id.'/redrive', [], $headers)
        ->assertStatus(202)
        ->assertExactJson(['status' => 'queued', 'delivery_id' => (string) $dead->id]);

    $dead->refresh();
    expect($dead->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($dead->attempts)->toBe(0)
        ->and($dead->last_error)->toBeNull()
        ->and($dead->last_response_code)->toBeNull()
        ->and($dead->next_attempt_at)->toBeNull()
        ->and($dead->delivered_at)->toBeNull();

    Queue::assertPushed(SendOutboundWebhook::class, 1);
    Queue::assertPushed(SendOutboundWebhook::class, fn (SendOutboundWebhook $job): bool => $job->deliveryId === $dead->id);

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'delivery.redrive')->firstOrFail();
    expect($audit->tenant_id)->toBe($a['tenant']->id)
        ->and($audit->actor_type)->toBe('tenant')
        ->and($audit->actor_id)->toBe($a['tenant']->id)
        ->and($audit->subject_type)->toBe(OutboundDelivery::class)
        ->and($audit->subject_id)->toBe($dead->id)
        ->and($audit->meta)->toBe(['previous_status' => 'dead', 'endpoint_id' => $endpointA->id]);

    $this->postJson('/api/deliveries/'.$foreign->id.'/redrive', [], $headers)->assertStatus(404);
    Queue::assertPushed(SendOutboundWebhook::class, 1);
    expect($foreign->fresh()->status)->toBe(OutboundDelivery::STATUS_FAILED);

    expect($attempts)->toHaveCount(2);
});

it('creates an endpoint with a one-time secret, encrypts it, lists without the secret and deletes with audit', function (): void {
    Queue::fake();
    $a = apiTenant('Tenant A', 'tenant-a');
    $b = apiTenant('Tenant B', 'tenant-b');
    $headers = authHeaders($a['token']);

    $response = $this->postJson('/api/endpoints', [
        'url' => 'https://93.184.216.34/webhooks',
        'events' => ['order.paid', 'order.paid'],
        'active' => true,
    ], $headers);

    $response->assertStatus(201)
        ->assertJsonStructure(['data' => ['id', 'url', 'events', 'active', 'consecutive_failures', 'circuit_open_until', 'created_at', 'updated_at', 'secret']]);

    $endpointId = (int) $response->json('data.id');
    $secret = (string) $response->json('data.secret');
    expect($secret)->toStartWith('whsec_')
        ->and(strlen($secret))->toBeGreaterThan(20)
        ->and($response->json('data.events'))->toBe(['order.paid'])
        ->and($response->json('data.url'))->toBe('https://93.184.216.34/webhooks')
        ->and($response->json('data.active'))->toBeTrue();

    $raw = DB::table('outbound_endpoints')->where('id', $endpointId)->first();
    expect($raw->secret_encrypted)->not->toBe($secret)
        ->and($raw->secret_encrypted)->not->toContain($secret)
        ->and(Crypt::decryptString((string) $raw->secret_encrypted))->toBe($secret);

    $model = OutboundEndpoint::withoutGlobalScope('tenant')->findOrFail($endpointId);
    expect($model->secret_encrypted)->toBe($secret);
    expect($model->toArray())->not->toHaveKey('secret_encrypted');

    $createdAudit = AuditLog::withoutGlobalScope('tenant')->where('action', 'endpoint.created')->firstOrFail();
    expect($createdAudit->tenant_id)->toBe($a['tenant']->id)
        ->and($createdAudit->actor_type)->toBe('tenant')
        ->and($createdAudit->actor_id)->toBe($a['tenant']->id)
        ->and($createdAudit->subject_type)->toBe(OutboundEndpoint::class)
        ->and($createdAudit->subject_id)->toBe($endpointId)
        ->and($createdAudit->meta)->toBe([
            'url' => 'https://93.184.216.34/webhooks',
            'events' => ['order.paid'],
            'active' => true,
        ]);
    expect(json_encode($createdAudit->meta))->not->toContain($secret);

    // The secret is never returned again: not in the list, not in the audit log, not in the model.
    $list = $this->getJson('/api/endpoints', $headers)->assertOk();
    $list->assertJsonPath('data.0.id', $endpointId)
        ->assertJsonMissingPath('data.0.secret')
        ->assertJsonMissingPath('data.0.secret_encrypted');
    expect($list->getContent())->not->toContain($secret);

    // Another tenant does not see the endpoint and cannot delete it.
    $bHeaders = authHeaders($b['token']);
    $foreignList = $this->getJson('/api/endpoints', $bHeaders)->assertOk();
    expect($foreignList->json('meta.total'))->toBe(0)
        ->and($foreignList->getContent())->not->toContain($secret);

    $this->deleteJson('/api/endpoints/'.$endpointId, [], $bHeaders)->assertStatus(404);
    expect(OutboundEndpoint::withoutGlobalScope('tenant')->find($endpointId))->not->toBeNull();

    $auditList = $this->getJson('/api/audit', authHeaders($a['token']))->assertOk();
    expect($auditList->getContent())->not->toContain($secret);
    $auditList->assertJsonPath('data.0.action', 'endpoint.created');

    // Owner deletes the endpoint: 204, removed, audit written.
    $this->deleteJson('/api/endpoints/'.$endpointId, [], authHeaders($a['token']))->assertNoContent();

    expect(OutboundEndpoint::withoutGlobalScope('tenant')->find($endpointId))->toBeNull();

    $deletedAudit = AuditLog::withoutGlobalScope('tenant')->where('action', 'endpoint.deleted')->firstOrFail();
    expect($deletedAudit->tenant_id)->toBe($a['tenant']->id)
        ->and($deletedAudit->subject_id)->toBe($endpointId)
        ->and($deletedAudit->meta)->toBe([
            'url' => 'https://93.184.216.34/webhooks',
            'events' => ['order.paid'],
        ]);

    $this->deleteJson('/api/endpoints/'.$endpointId, [], authHeaders($a['token']))->assertStatus(404);
});

it('validates endpoint creation and rejects SSRF URLs with 422', function (): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $headers = authHeaders($a['token']);

    $this->postJson('/api/endpoints', [], $headers)
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['url', 'events']]);

    $this->postJson('/api/endpoints', ['url' => 'https://93.184.216.34/webhooks', 'events' => []], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['events']);

    $this->postJson('/api/endpoints', ['url' => 'https://93.184.216.34/webhooks', 'events' => 'order.paid'], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['events']);

    expect(OutboundEndpoint::withoutGlobalScope('tenant')->count())->toBe(0);
});

it('rejects private and non-http endpoint URLs through SSRF validation', function (string $url): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $headers = authHeaders($a['token']);

    $this->postJson('/api/endpoints', ['url' => $url, 'events' => ['order.paid']], $headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['url']);

    expect(OutboundEndpoint::withoutGlobalScope('tenant')->count())->toBe(0);
})->with([
    'loopback' => ['http://127.0.0.1:8080/webhook'],
    'private 10/8' => ['http://10.0.0.5/webhook'],
    'private 172.16/12' => ['http://172.16.5.4/webhook'],
    'private 192.168/16' => ['http://192.168.1.10/webhook'],
    'metadata' => ['http://169.254.169.254/latest/meta-data'],
    'file scheme' => ['file:///etc/passwd'],
    'gopher scheme' => ['gopher://93.184.216.34/_test'],
    'credentials in URL' => ['https://user:pass@93.184.216.34/webhook'],
]);

it('creates inactive endpoints when active is false and defaults active to true', function (): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $headers = authHeaders($a['token']);

    $first = $this->postJson('/api/endpoints', ['url' => 'https://93.184.216.34/one', 'events' => ['order.paid']], $headers)->assertStatus(201);
    $second = $this->postJson('/api/endpoints', ['url' => 'https://93.184.216.34/two', 'events' => ['order.paid'], 'active' => false], $headers)->assertStatus(201);

    expect($first->json('data.active'))->toBeTrue()
        ->and($second->json('data.active'))->toBeFalse()
        ->and(OutboundEndpoint::withoutGlobalScope('tenant')->where('active', false)->count())->toBe(1);
});

it('lists only the tenant audit log with filters and pagination', function (): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $b = apiTenant('Tenant B', 'tenant-b');
    $headers = authHeaders($a['token']);

    AuditLog::withoutGlobalScope('tenant')->create([
        'tenant_id' => $a['tenant']->id,
        'actor_type' => 'tenant',
        'actor_id' => $a['tenant']->id,
        'action' => 'endpoint.created',
        'subject_type' => OutboundEndpoint::class,
        'subject_id' => 1,
        'meta' => ['url' => 'https://93.184.216.34/hook'],
        'created_at' => now()->subMinute(),
    ]);
    AuditLog::withoutGlobalScope('tenant')->create([
        'tenant_id' => $a['tenant']->id,
        'actor_type' => 'user',
        'actor_id' => 99,
        'action' => 'event.redrive',
        'subject_type' => WebhookEvent::class,
        'subject_id' => 2,
        'meta' => ['previous_status' => 'failed'],
        'created_at' => now(),
    ]);
    AuditLog::withoutGlobalScope('tenant')->create([
        'tenant_id' => $b['tenant']->id,
        'actor_type' => 'tenant',
        'actor_id' => $b['tenant']->id,
        'action' => 'endpoint.created',
        'subject_type' => OutboundEndpoint::class,
        'subject_id' => 3,
        'meta' => null,
        'created_at' => now(),
    ]);

    $response = $this->getJson('/api/audit', $headers)->assertOk();
    $response->assertJsonStructure([
        'data' => [['id', 'tenant_id', 'actor_type', 'actor_id', 'action', 'subject_type', 'subject_id', 'meta', 'created_at']],
        'meta' => ['current_page', 'per_page', 'total'],
        'links',
    ]);
    expect($response->json('meta.total'))->toBe(2)
        ->and(collect($response->json('data'))->pluck('action')->all())->toBe(['event.redrive', 'endpoint.created']);

    $filtered = $this->getJson('/api/audit?action=endpoint.created&per_page=1', $headers)->assertOk();
    expect($filtered->json('meta.total'))->toBe(1)
        ->and($filtered->json('meta.per_page'))->toBe(1)
        ->and($filtered->json('data.0.action'))->toBe('endpoint.created');
});

it('stores source and endpoint secrets encrypted and hashes Sanctum tokens', function (): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $source = $a['source'];

    $rawSource = DB::table('webhook_sources')->where('id', $source->id)->value('secret_encrypted');
    expect($rawSource)->not->toBe('inbound-secret-tenant-a')
        ->and($rawSource)->not->toContain('inbound-secret-tenant-a')
        ->and(Crypt::decryptString((string) $rawSource))->toBe('inbound-secret-tenant-a');

    $created = $this->postJson('/api/endpoints', [
        'url' => 'https://93.184.216.34/secure',
        'events' => ['order.paid'],
    ], authHeaders($a['token']))->assertStatus(201);

    $endpointSecret = (string) $created->json('data.secret');
    $rawEndpoint = DB::table('outbound_endpoints')->where('id', $created->json('data.id'))->value('secret_encrypted');
    expect($rawEndpoint)->not->toBe($endpointSecret)
        ->and(Crypt::decryptString((string) $rawEndpoint))->toBe($endpointSecret);

    [$tokenId, $plainPart] = explode('|', $a['token'], 2);
    $row = DB::table('personal_access_tokens')->where('id', (int) $tokenId)->first();
    expect($row->token)->toBe(hash('sha256', $plainPart))
        ->and($row->token)->not->toBe($plainPart)
        ->and($row->tokenable_type)->toBe(Tenant::class)
        ->and($row->tokenable_id)->toBe($a['tenant']->id);

    // Revoking the token immediately blocks further API access.
    $this->getJson('/api/endpoints', authHeaders($a['token']))->assertOk();
    DB::table('personal_access_tokens')->where('id', (int) $tokenId)->delete();
    $this->getJson('/api/endpoints', authHeaders($a['token']))->assertStatus(401);
});

it('throttles API requests per tenant with 429 and Retry-After', function (): void {
    config(['webhook-hub.api_rate_limit_per_minute' => 2]);
    $a = apiTenant('Tenant A', 'tenant-a');
    $b = apiTenant('Tenant B', 'tenant-b');

    $this->getJson('/api/events', authHeaders($a['token']))->assertOk();
    $this->getJson('/api/events', authHeaders($a['token']))->assertOk();
    $limited = $this->getJson('/api/events', authHeaders($a['token']));

    $limited->assertStatus(429)
        ->assertHeader('Retry-After');
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0);

    // Other tenant has an independent bucket.
    $this->getJson('/api/events', authHeaders($b['token']))->assertOk();
});

it('returns JSON errors for unknown API routes and model lookups', function (): void {
    $a = apiTenant('Tenant A', 'tenant-a');
    $headers = authHeaders($a['token']);

    $this->getJson('/api/does-not-exist', $headers)
        ->assertStatus(404)
        ->assertJsonStructure(['message']);

    $this->getJson('/api/events/999999', $headers)
        ->assertStatus(404)
        ->assertJsonStructure(['message']);
});
