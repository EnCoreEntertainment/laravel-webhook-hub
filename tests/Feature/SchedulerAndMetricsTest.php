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
use App\Services\WebhookMetrics;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\PersonalAccessToken;

afterEach(function (): void {
    Carbon::setTestNow();
});

it('schedules cleanup, stale reopen, failed-job pruning and Horizon snapshots', function (): void {
    $this->artisan('schedule:list')->assertSuccessful();

    $events = collect(app(Schedule::class)->events());

    $find = static fn (string $needle) => $events->first(
        static fn ($event): bool => str_contains((string) $event->command, $needle),
    );

    $cleanup = $find('webhook-hub:cleanup');
    expect($cleanup)->not->toBeNull()
        ->and($cleanup->expression)->toBe('0 * * * *')
        ->and($cleanup->withoutOverlapping)->toBeTrue();

    $reopen = $find('webhook-hub:reopen-stale');
    expect($reopen)->not->toBeNull()
        ->and($reopen->expression)->toBe('*/5 * * * *')
        ->and($reopen->withoutOverlapping)->toBeTrue();

    $prune = $find('queue:prune-failed');
    expect($prune)->not->toBeNull()
        ->and($prune->command)->toContain('--hours=168')
        ->and($prune->expression)->toBe('0 0 * * *')
        ->and($prune->withoutOverlapping)->toBeTrue();

    $snapshot = $find('horizon:snapshot');
    expect($snapshot)->not->toBeNull()
        ->and($snapshot->expression)->toBe('*/5 * * * *');
});

it('deletes only old terminal inbound events and old delivery attempts during cleanup', function (): void {
    Carbon::setTestNow('2026-12-20 12:00:00');
    config(['webhook-hub.retention_days' => 30]);

    $oldProcessed = WebhookEvent::factory()->processed()->create();
    $oldFailed = WebhookEvent::factory()->failed()->create();
    $oldQueued = WebhookEvent::factory()->create(['status' => WebhookEvent::STATUS_QUEUED, 'attempts' => 0]);
    $oldProcessing = WebhookEvent::factory()->create(['status' => WebhookEvent::STATUS_PROCESSING, 'attempts' => 1]);
    $recentProcessed = WebhookEvent::factory()->processed()->create();

    foreach ([$oldProcessed, $oldFailed, $oldQueued, $oldProcessing] as $old) {
        DB::table('webhook_events')->where('id', $old->id)->update([
            'created_at' => now()->subDays(31),
            'updated_at' => now()->subDays(31),
        ]);
    }

    $endpoint = OutboundEndpoint::factory()->create();
    $delivery = OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
    ]);
    $oldAttempt = DeliveryAttempt::factory()->create([
        'delivery_id' => $delivery->id,
        'attempt' => 1,
        'started_at' => now()->subDays(31),
    ]);
    $recentAttempt = DeliveryAttempt::factory()->create([
        'delivery_id' => $delivery->id,
        'attempt' => 2,
        'started_at' => now()->subDays(2),
    ]);

    $this->artisan('webhook-hub:cleanup')
        ->expectsOutputToContain('Deleted 2 webhook events and 1 delivery attempts older than 30 days.')
        ->assertSuccessful();

    $remainingEventIds = WebhookEvent::withoutGlobalScope('tenant')->pluck('id')->all();
    expect($remainingEventIds)->toContain($oldQueued->id, $oldProcessing->id, $recentProcessed->id)
        ->and($remainingEventIds)->not->toContain($oldProcessed->id, $oldFailed->id);

    $remainingAttemptIds = DeliveryAttempt::query()->pluck('id')->all();
    expect($remainingAttemptIds)->toBe([$recentAttempt->id]);

    // The delivery itself is kept even when its old attempts are pruned.
    expect(OutboundDelivery::withoutGlobalScope('tenant')->find($delivery->id))->not->toBeNull();
});

it('reopens stale processing and delivering records and moves exhausted ones to DLQ', function (): void {
    Queue::fake();
    Carbon::setTestNow('2026-12-20 12:00:00');
    config([
        'webhook-hub.stale_after_minutes' => 10,
        'webhook-hub.inbound.max_attempts' => 5,
        'webhook-hub.outbound.max_attempts' => 5,
    ]);

    $staleEvent = WebhookEvent::factory()->create([
        'status' => WebhookEvent::STATUS_PROCESSING,
        'attempts' => 2,
    ]);
    $exhaustedEvent = WebhookEvent::factory()->create([
        'status' => WebhookEvent::STATUS_PROCESSING,
        'attempts' => 5,
    ]);
    $freshEvent = WebhookEvent::factory()->create([
        'status' => WebhookEvent::STATUS_PROCESSING,
        'attempts' => 1,
    ]);

    DB::table('webhook_events')->whereIn('id', [$staleEvent->id, $exhaustedEvent->id])->update([
        'updated_at' => now()->subMinutes(20),
    ]);

    $endpoint = OutboundEndpoint::factory()->create();
    $staleDelivery = OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_DELIVERING,
        'attempts' => 2,
    ]);
    $exhaustedDelivery = OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_DELIVERING,
        'attempts' => 5,
    ]);
    $freshDelivery = OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_DELIVERING,
        'attempts' => 1,
    ]);

    DB::table('outbound_deliveries')->whereIn('id', [$staleDelivery->id, $exhaustedDelivery->id])->update([
        'updated_at' => now()->subMinutes(20),
    ]);

    $this->artisan('webhook-hub:reopen-stale')
        ->expectsOutputToContain('Reopened 1 events and 1 deliveries; moved 1 events and 1 deliveries to DLQ.')
        ->assertSuccessful();

    $staleEvent->refresh();
    $exhaustedEvent->refresh();
    $freshEvent->refresh();

    expect($staleEvent->status)->toBe(WebhookEvent::STATUS_QUEUED)
        ->and($staleEvent->last_error)->toBe('Reopened stale processing event.')
        ->and($exhaustedEvent->status)->toBe(WebhookEvent::STATUS_FAILED)
        ->and($exhaustedEvent->last_error)->toContain('attempts exhausted')
        ->and($freshEvent->status)->toBe(WebhookEvent::STATUS_PROCESSING);

    $staleDelivery->refresh();
    $exhaustedDelivery->refresh();
    $freshDelivery->refresh();

    expect($staleDelivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($staleDelivery->next_attempt_at?->equalTo(now()))->toBeTrue()
        ->and($staleDelivery->last_error)->toBe('Reopened stale delivering delivery.')
        ->and($exhaustedDelivery->status)->toBe(OutboundDelivery::STATUS_DEAD)
        ->and($exhaustedDelivery->next_attempt_at)->toBeNull()
        ->and($exhaustedDelivery->last_error)->toContain('attempts exhausted')
        ->and($freshDelivery->status)->toBe(OutboundDelivery::STATUS_DELIVERING);

    Queue::assertPushed(ProcessWebhookEvent::class, 1);
    Queue::assertPushed(ProcessWebhookEvent::class, fn (ProcessWebhookEvent $job): bool => $job->eventId === $staleEvent->id);
    Queue::assertPushed(SendOutboundWebhook::class, 1);
    Queue::assertPushed(SendOutboundWebhook::class, fn (SendOutboundWebhook $job): bool => $job->deliveryId === $staleDelivery->id);
});

it('exposes Prometheus metrics with counters, DLQ size and queue sizes', function (): void {
    Queue::fake();

    $metrics = app(WebhookMetrics::class);
    $metrics->inbound('accepted');
    $metrics->inbound('accepted');
    $metrics->inbound('duplicate');
    $metrics->inbound('processed');
    $metrics->outbound('delivered');
    $metrics->outbound('failed');
    $metrics->outbound('failed');
    $metrics->deliveryAttempt();
    $metrics->deliveryAttempt();
    $metrics->deliveryAttempt();

    WebhookEvent::factory()->failed()->count(2)->create();
    WebhookEvent::factory()->processed()->create();

    $endpoint = OutboundEndpoint::factory()->create();
    OutboundDelivery::factory()->dead()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
    ]);
    OutboundDelivery::factory()->failed()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
    ]);
    OutboundDelivery::factory()->create([
        'tenant_id' => $endpoint->tenant_id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_DELIVERED,
    ]);

    ProcessWebhookEvent::dispatch(1234);
    SendOutboundWebhook::dispatch(5678);

    $response = $this->get('/metrics');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')
        ->assertHeader('X-Request-Id');

    $content = (string) $response->getContent();

    expect($content)
        ->toContain('# TYPE webhook_in_total counter')
        ->toContain('webhook_in_total{status="accepted"} 2')
        ->toContain('webhook_in_total{status="duplicate"} 1')
        ->toContain('webhook_in_total{status="processed"} 1')
        ->toContain('webhook_in_total{status="failed"} 0')
        ->toContain('# TYPE webhook_out_total counter')
        ->toContain('webhook_out_total{status="delivered"} 1')
        ->toContain('webhook_out_total{status="failed"} 2')
        ->toContain('webhook_out_total{status="dead"} 0')
        ->toContain('# TYPE delivery_attempts_total counter')
        ->toContain('delivery_attempts_total 3')
        ->toContain('# TYPE dlq_size gauge')
        ->toContain('dlq_size 4')
        ->toContain('# TYPE queue_size gauge')
        ->toContain('queue_size{queue="webhooks-in"} 1')
        ->toContain('queue_size{queue="webhooks-out"} 1')
        ->toEndWith("\n");
});

it('serves the health endpoint and assigns or echoes X-Request-Id', function (): void {
    $this->get('/up')->assertOk();

    $home = $this->get('/');
    $home->assertOk()->assertHeader('X-Request-Id');
    $generated = (string) $home->headers->get('X-Request-Id');
    expect($generated)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');

    $this->get('/', ['X-Request-Id' => 'client-req-42'])
        ->assertOk()
        ->assertHeader('X-Request-Id', 'client-req-42');

    $sanitized = $this->get('/', ['X-Request-Id' => '../../bad value']);
    $sanitized->assertOk();
    expect((string) $sanitized->headers->get('X-Request-Id'))->not->toContain('..')
        ->and((string) $sanitized->headers->get('X-Request-Id'))->toMatch('/^[0-9a-f-]{36}$/');
});

it('redrives events and deliveries through CLI commands with system actor audit', function (): void {
    Queue::fake();

    $tenant = Tenant::factory()->create();
    $source = WebhookSource::factory()->create(['tenant_id' => $tenant->id]);
    $event = WebhookEvent::factory()->failed()->create([
        'tenant_id' => $tenant->id,
        'source_id' => $source->id,
    ]);
    $endpoint = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id]);
    $delivery = OutboundDelivery::factory()->dead()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
    ]);

    $this->artisan('webhook-hub:redrive-event', ['id' => $event->id])
        ->expectsOutputToContain('queued for redrive')
        ->assertSuccessful();

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::STATUS_QUEUED)
        ->and($event->attempts)->toBe(0)
        ->and($event->last_error)->toBeNull();

    Queue::assertPushed(ProcessWebhookEvent::class, fn (ProcessWebhookEvent $job): bool => $job->eventId === $event->id);

    $eventAudit = AuditLog::withoutGlobalScope('tenant')->where('action', 'event.redrive')->firstOrFail();
    expect($eventAudit->actor_type)->toBe('system')
        ->and($eventAudit->actor_id)->toBeNull()
        ->and($eventAudit->tenant_id)->toBe($tenant->id)
        ->and($eventAudit->subject_id)->toBe($event->id)
        ->and($eventAudit->meta)->toBe(['previous_status' => WebhookEvent::STATUS_FAILED]);

    $this->artisan('webhook-hub:redrive-delivery', ['id' => $delivery->id])
        ->expectsOutputToContain('queued for redrive')
        ->assertSuccessful();

    $delivery->refresh();
    expect($delivery->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($delivery->attempts)->toBe(0)
        ->and($delivery->last_error)->toBeNull();

    Queue::assertPushed(SendOutboundWebhook::class, fn (SendOutboundWebhook $job): bool => $job->deliveryId === $delivery->id);

    $deliveryAudit = AuditLog::withoutGlobalScope('tenant')->where('action', 'delivery.redrive')->firstOrFail();
    expect($deliveryAudit->actor_type)->toBe('system')
        ->and($deliveryAudit->actor_id)->toBeNull()
        ->and($deliveryAudit->tenant_id)->toBe($tenant->id)
        ->and($deliveryAudit->subject_id)->toBe($delivery->id);

    $this->artisan('webhook-hub:redrive-event', ['id' => 999999])
        ->expectsOutputToContain('not found')
        ->assertFailed();
    $this->artisan('webhook-hub:redrive-delivery', ['id' => 999999])
        ->expectsOutputToContain('not found')
        ->assertFailed();
});

it('issues Sanctum tokens for a tenant by name or id through the CLI command', function (): void {
    $tenant = Tenant::factory()->create(['name' => 'CLI Tenant']);

    expect(Artisan::call('webhook-hub:issue-token', [
        'tenant' => 'CLI Tenant',
        '--name' => 'ci-token',
    ]))->toBe(0);

    $token = trim(Artisan::output());
    expect($token)->toMatch('/^\d+\|[A-Za-z0-9]+$/');

    $model = PersonalAccessToken::findToken($token);
    expect($model)->not->toBeNull()
        ->and($model->tokenable_type)->toBe(Tenant::class)
        ->and($model->tokenable_id)->toBe($tenant->id)
        ->and($model->name)->toBe('ci-token');

    expect(Artisan::call('webhook-hub:issue-token', [
        'tenant' => (string) $tenant->id,
    ]))->toBe(0);

    $secondToken = trim(Artisan::output());
    expect($secondToken)->toMatch('/^\d+\|[A-Za-z0-9]+$/');

    $secondModel = PersonalAccessToken::findToken($secondToken);
    expect($secondModel)->not->toBeNull()
        ->and($secondModel->name)->toBe('cli')
        ->and($secondModel->tokenable_id)->toBe($tenant->id);

    expect(Artisan::call('webhook-hub:issue-token', ['tenant' => 'missing-tenant']))->toBe(1);
    expect(Artisan::output())->toContain('Tenant not found.');
});
