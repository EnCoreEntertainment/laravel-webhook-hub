<?php

declare(strict_types=1);

use App\Filament\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Filament\Resources\AuditLogResource\Pages\ViewAuditLog;
use App\Filament\Resources\OutboundDeliveryResource\Pages\ListOutboundDeliveries;
use App\Filament\Resources\OutboundDeliveryResource\Pages\ViewOutboundDelivery;
use App\Filament\Resources\OutboundDeliveryResource\RelationManagers\DeliveryAttemptsRelationManager;
use App\Filament\Resources\OutboundEndpointResource\Pages\CreateOutboundEndpoint;
use App\Filament\Resources\OutboundEndpointResource\Pages\EditOutboundEndpoint;
use App\Filament\Resources\OutboundEndpointResource\Pages\ListOutboundEndpoints;
use App\Filament\Resources\WebhookEventResource\Pages\ListWebhookEvents;
use App\Filament\Resources\WebhookEventResource\Pages\ViewWebhookEvent;
use App\Jobs\ProcessWebhookEvent;
use App\Jobs\SendOutboundWebhook;
use App\Models\AuditLog;
use App\Models\DeliveryAttempt;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

function adminUser(): User
{
    return User::factory()->create(['is_admin' => true]);
}

it('redirects guests to the Filament login page and allows guests to see it', function (): void {
    $this->get('/admin')->assertRedirect('/admin/login');
    $this->get('/admin/login')->assertOk()->assertSee('Webhook Hub');
});

it('forbids authenticated non-admin users from the admin panel', function (): void {
    $user = User::factory()->create(['is_admin' => false]);

    $this->actingAs($user)->get('/admin')->assertForbidden();
    $this->actingAs($user)->get('/admin/events')->assertForbidden();
});

it('renders the admin dashboard and every resource page for an admin', function (): void {
    $admin = adminUser();
    $tenant = Tenant::factory()->create();
    $source = WebhookSource::factory()->create(['tenant_id' => $tenant->id]);
    $event = WebhookEvent::factory()->processed()->create([
        'tenant_id' => $tenant->id,
        'source_id' => $source->id,
    ]);
    $endpoint = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id]);
    $delivery = OutboundDelivery::factory()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
    ]);
    $audit = AuditLog::factory()->create(['tenant_id' => $tenant->id]);

    $this->actingAs($admin);

    $this->get('/admin')->assertOk();
    $this->get('/admin/events')->assertOk();
    $this->get('/admin/events/'.$event->id)->assertOk();
    $this->get('/admin/deliveries')->assertOk();
    $this->get('/admin/deliveries/'.$delivery->id)->assertOk();
    $this->get('/admin/endpoints')->assertOk();
    $this->get('/admin/endpoints/create')->assertOk();
    $this->get('/admin/endpoints/'.$endpoint->id.'/edit')->assertOk();
    $this->get('/admin/audit-logs')->assertOk();
    $this->get('/admin/audit-logs/'.$audit->id)->assertOk();
});

it('filters the inbound events table by DLQ and redrives a failed event from the table action', function (): void {
    Queue::fake();
    $admin = adminUser();
    $this->actingAs($admin);

    $failed = WebhookEvent::factory()->failed()->create();
    $processed = WebhookEvent::factory()->processed()->create();

    Livewire::test(ListWebhookEvents::class)
        ->assertCanSeeTableRecords([$failed, $processed])
        ->filterTable('dlq', true)
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$processed])
        ->resetTableFilters()
        ->assertTableActionVisible('redrive', $failed)
        ->assertTableActionHidden('redrive', $processed)
        ->callAction(TestAction::make('redrive')->table($failed))
        ->assertNotified('Event queued for redrive');

    $failed->refresh();
    expect($failed->status)->toBe(WebhookEvent::STATUS_QUEUED)
        ->and($failed->attempts)->toBe(0)
        ->and($failed->last_error)->toBeNull();

    Queue::assertPushed(ProcessWebhookEvent::class, 1);
    Queue::assertPushed(ProcessWebhookEvent::class, fn (ProcessWebhookEvent $job): bool => $job->eventId === $failed->id);

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'event.redrive')->firstOrFail();
    expect($audit->actor_type)->toBe('user')
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->tenant_id)->toBe($failed->tenant_id)
        ->and($audit->subject_id)->toBe($failed->id)
        ->and($audit->meta)->toBe(['previous_status' => WebhookEvent::STATUS_FAILED]);
});

it('redrives an inbound event from the view page header action', function (): void {
    Queue::fake();
    $admin = adminUser();
    $this->actingAs($admin);

    $failed = WebhookEvent::factory()->failed()->create();
    $processed = WebhookEvent::factory()->processed()->create();

    Livewire::test(ViewWebhookEvent::class, ['record' => $failed->getKey()])
        ->assertActionVisible('redrive')
        ->callAction('redrive')
        ->assertNotified('Event queued for redrive');

    expect($failed->fresh()->status)->toBe(WebhookEvent::STATUS_QUEUED);
    Queue::assertPushed(ProcessWebhookEvent::class, 1);

    Livewire::test(ViewWebhookEvent::class, ['record' => $processed->getKey()])
        ->assertActionHidden('redrive');
});

it('filters the deliveries table by DLQ and redrives a dead delivery from the table and view pages', function (): void {
    Queue::fake();
    $admin = adminUser();
    $this->actingAs($admin);

    $tenant = Tenant::factory()->create();
    $endpoint = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id]);
    $dead = OutboundDelivery::factory()->dead()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
    ]);
    $delivered = OutboundDelivery::factory()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
        'status' => OutboundDelivery::STATUS_DELIVERED,
        'attempts' => 1,
        'delivered_at' => now(),
    ]);

    Livewire::test(ListOutboundDeliveries::class)
        ->assertCanSeeTableRecords([$dead, $delivered])
        ->filterTable('dlq', true)
        ->assertCanSeeTableRecords([$dead])
        ->assertCanNotSeeTableRecords([$delivered])
        ->resetTableFilters()
        ->assertTableActionVisible('redrive', $dead)
        ->assertTableActionHidden('redrive', $delivered)
        ->callAction(TestAction::make('redrive')->table($dead))
        ->assertNotified('Delivery queued for redrive');

    $dead->refresh();
    expect($dead->status)->toBe(OutboundDelivery::STATUS_PENDING)
        ->and($dead->attempts)->toBe(0)
        ->and($dead->last_error)->toBeNull()
        ->and($dead->next_attempt_at)->toBeNull();

    Queue::assertPushed(SendOutboundWebhook::class, 1);
    Queue::assertPushed(SendOutboundWebhook::class, fn (SendOutboundWebhook $job): bool => $job->deliveryId === $dead->id);

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'delivery.redrive')->firstOrFail();
    expect($audit->actor_type)->toBe('user')
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->tenant_id)->toBe($tenant->id)
        ->and($audit->subject_id)->toBe($dead->id)
        ->and($audit->meta['previous_status'])->toBe(OutboundDelivery::STATUS_DEAD)
        ->and($audit->meta['endpoint_id'])->toBe($endpoint->id);

    // The view page exposes the redrive header action for DLQ records and
    // hides it once the delivery is no longer in a DLQ state.
    Livewire::test(ViewOutboundDelivery::class, ['record' => $dead->getKey()])
        ->assertActionHidden('redrive');

    $failed = OutboundDelivery::factory()->failed()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
    ]);

    Livewire::test(ViewOutboundDelivery::class, ['record' => $failed->getKey()])
        ->assertActionVisible('redrive')
        ->callAction('redrive')
        ->assertNotified('Delivery queued for redrive');

    expect($failed->fresh()->status)->toBe(OutboundDelivery::STATUS_PENDING);
    Queue::assertPushed(SendOutboundWebhook::class, 2);
});

it('shows read-only attempt history on the delivery view page', function (): void {
    $admin = adminUser();
    $this->actingAs($admin);

    $tenant = Tenant::factory()->create();
    $endpoint = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id]);
    $delivery = OutboundDelivery::factory()->create([
        'tenant_id' => $tenant->id,
        'endpoint_id' => $endpoint->id,
    ]);
    $first = DeliveryAttempt::factory()->create([
        'delivery_id' => $delivery->id,
        'attempt' => 1,
        'status_code' => 500,
        'response_ms' => 120,
        'error' => 'HTTP 500',
        'started_at' => now()->subMinutes(5),
        'finished_at' => now()->subMinutes(5)->addMilliseconds(120),
    ]);
    $second = DeliveryAttempt::factory()->create([
        'delivery_id' => $delivery->id,
        'attempt' => 2,
        'status_code' => 200,
        'response_ms' => 40,
        'error' => null,
        'started_at' => now()->subMinute(),
        'finished_at' => now()->subMinute()->addMilliseconds(40),
    ]);

    $relationManager = Livewire::test(DeliveryAttemptsRelationManager::class, [
        'ownerRecord' => $delivery,
        'pageClass' => ViewOutboundDelivery::class,
    ]);

    expect($relationManager->instance()->isReadOnly())->toBeTrue();

    $relationManager
        ->assertCanSeeTableRecords([$first, $second], inOrder: true)
        ->assertSee('HTTP 500')
        ->assertSee('200');
});

it('validates endpoint URLs with the SSRF guard in the admin create form', function (): void {
    $admin = adminUser();
    $tenant = Tenant::factory()->create();
    $this->actingAs($admin);

    foreach (['http://127.0.0.1/hook', 'http://10.0.0.5/hook', 'file:///etc/passwd'] as $url) {
        Livewire::test(CreateOutboundEndpoint::class)
            ->fillForm([
                'tenant_id' => $tenant->id,
                'url' => $url,
                'events' => ['order.paid'],
                'active' => true,
            ])
            ->call('create')
            ->assertHasFormErrors(['url']);
    }

    expect(OutboundEndpoint::withoutGlobalScope('tenant')->count())->toBe(0)
        ->and(AuditLog::withoutGlobalScope('tenant')->count())->toBe(0);
});

it('creates an endpoint in the admin panel, encrypts its secret, audits it and notifies once', function (): void {
    $admin = adminUser();
    $tenant = Tenant::factory()->create();
    $this->actingAs($admin);

    Livewire::test(CreateOutboundEndpoint::class)
        ->fillForm([
            'tenant_id' => $tenant->id,
            'url' => 'https://93.184.216.34/webhook',
            'events' => ['order.paid'],
            'active' => true,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $endpoint = OutboundEndpoint::withoutGlobalScope('tenant')->sole();
    expect($endpoint->tenant_id)->toBe($tenant->id)
        ->and($endpoint->url)->toBe('https://93.184.216.34/webhook')
        ->and($endpoint->events)->toBe(['order.paid'])
        ->and($endpoint->active)->toBeTrue();

    $rawSecret = (string) DB::table('outbound_endpoints')->where('id', $endpoint->id)->value('secret_encrypted');
    expect($rawSecret)->not->toStartWith('whsec_');
    $plainSecret = Crypt::decryptString($rawSecret);
    expect($plainSecret)->toStartWith('whsec_');

    $audit = AuditLog::withoutGlobalScope('tenant')->where('action', 'endpoint.created')->firstOrFail();
    expect($audit->actor_type)->toBe('user')
        ->and($audit->actor_id)->toBe($admin->id)
        ->and($audit->tenant_id)->toBe($tenant->id)
        ->and($audit->subject_id)->toBe($endpoint->id)
        ->and($audit->meta)->toMatchArray([
            'url' => 'https://93.184.216.34/webhook',
            'events' => ['order.paid'],
            'active' => true,
        ])
        ->and($audit->meta)->not->toHaveKey('secret');

    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    $notifications = $mailbox->pull();

    $createdNotification = collect($notifications)->firstWhere('title', 'Outbound endpoint created');

    expect($createdNotification)->not->toBeNull()
        ->and((string) $createdNotification['body'])->toContain($plainSecret)
        ->and($createdNotification['duration'])->toBe('persistent');
});

it('deletes an endpoint from the edit page and the table, auditing both deletions', function (): void {
    $admin = adminUser();
    $tenant = Tenant::factory()->create();
    $first = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id]);
    $second = OutboundEndpoint::factory()->create(['tenant_id' => $tenant->id]);
    $this->actingAs($admin);

    Livewire::test(EditOutboundEndpoint::class, ['record' => $first->getKey()])
        ->callAction('delete');

    expect(OutboundEndpoint::withoutGlobalScope('tenant')->find($first->id))->toBeNull();

    $editAudit = AuditLog::withoutGlobalScope('tenant')->where('action', 'endpoint.deleted')->firstOrFail();
    expect($editAudit->actor_type)->toBe('user')
        ->and($editAudit->actor_id)->toBe($admin->id)
        ->and($editAudit->tenant_id)->toBe($tenant->id)
        ->and($editAudit->subject_id)->toBe($first->id)
        ->and($editAudit->meta['url'])->toBe($first->url);

    Livewire::test(ListOutboundEndpoints::class)
        ->assertCanSeeTableRecords([$second])
        ->callAction(TestAction::make('delete')->table($second));

    expect(OutboundEndpoint::withoutGlobalScope('tenant')->count())->toBe(0)
        ->and(AuditLog::withoutGlobalScope('tenant')->where('action', 'endpoint.deleted')->count())->toBe(2);
});

it('lists and views audit log entries in the admin panel', function (): void {
    $admin = adminUser();
    $tenant = Tenant::factory()->create();
    $matching = AuditLog::factory()->create([
        'tenant_id' => $tenant->id,
        'action' => 'endpoint.created',
        'meta' => ['url' => 'https://93.184.216.34/webhook'],
    ]);
    $other = AuditLog::factory()->create([
        'tenant_id' => $tenant->id,
        'action' => 'delivery.redrive',
    ]);
    $this->actingAs($admin);

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords([$matching, $other])
        ->filterTable('action', 'endpoint.created')
        ->assertCanSeeTableRecords([$matching])
        ->assertCanNotSeeTableRecords([$other]);

    Livewire::test(ViewAuditLog::class, ['record' => $matching->getKey()])
        ->assertSee('endpoint.created')
        ->assertSee('https://93.184.216.34/webhook');
});
