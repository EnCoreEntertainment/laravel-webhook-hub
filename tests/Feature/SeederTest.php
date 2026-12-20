<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookSource;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

it('seeds the demo dataset idempotently with encrypted secrets and a hashed admin password', function (): void {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    $users = User::query()->get();
    expect($users)->toHaveCount(1);
    $admin = $users->first();
    expect($admin->email)->toBe('admin@example.test')
        ->and($admin->is_admin)->toBeTrue()
        ->and(Hash::check('demo-admin-password', $admin->password))->toBeTrue();

    $tenants = Tenant::query()->get();
    expect($tenants)->toHaveCount(1);
    $tenant = $tenants->first();
    expect($tenant->name)->toBe('Demo Tenant');

    $sources = WebhookSource::withoutGlobalScope('tenant')->get();
    expect($sources)->toHaveCount(1);
    $source = $sources->first();
    expect($source->slug)->toBe('demo')
        ->and($source->tenant_id)->toBe($tenant->id)
        ->and($source->secret_encrypted)->toBe('demo-inbound-secret')
        ->and($source->signature_header)->toBe('X-Signature')
        ->and($source->timestamp_header)->toBe('X-Timestamp')
        ->and($source->tolerance_seconds)->toBe(300)
        ->and($source->active)->toBeTrue();

    $rawInbound = (string) DB::table('webhook_sources')->where('id', $source->id)->value('secret_encrypted');
    expect($rawInbound)->not->toContain('demo-inbound-secret')
        ->and(Crypt::decryptString($rawInbound))->toBe('demo-inbound-secret');

    $endpoints = OutboundEndpoint::withoutGlobalScope('tenant')->get();
    expect($endpoints)->toHaveCount(1);
    $endpoint = $endpoints->first();
    expect($endpoint->tenant_id)->toBe($tenant->id)
        ->and($endpoint->url)->toBe('http://mock-provider:8080/webhook')
        ->and($endpoint->events)->toBe(['order.paid'])
        ->and($endpoint->active)->toBeTrue()
        ->and($endpoint->consecutive_failures)->toBe(0)
        ->and($endpoint->circuit_open_until)->toBeNull()
        ->and($endpoint->secret_encrypted)->toBe('demo-outbound-secret');

    $rawOutbound = (string) DB::table('outbound_endpoints')->where('id', $endpoint->id)->value('secret_encrypted');
    expect($rawOutbound)->not->toContain('demo-outbound-secret')
        ->and(Crypt::decryptString($rawOutbound))->toBe('demo-outbound-secret');

    expect(AuditLog::withoutGlobalScope('tenant')->count())->toBe(0);
});
