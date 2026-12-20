<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\OutboundEndpoint;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WebhookSource;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed demo data idempotently. All values are demo-only and come from env.
     */
    public function run(): void
    {
        $adminEmail = (string) env('ADMIN_EMAIL', 'admin@example.test');
        $adminPassword = (string) env('ADMIN_PASSWORD', 'demo-admin-password');

        User::query()->updateOrCreate(
            ['email' => $adminEmail],
            [
                'name' => 'Admin',
                'password' => $adminPassword,
                'is_admin' => true,
            ],
        );

        $tenantName = (string) env('DEMO_TENANT_NAME', 'Demo Tenant');
        $tenant = Tenant::query()->firstOrCreate(['name' => $tenantName]);

        WebhookSource::withoutGlobalScope('tenant')->updateOrCreate(
            ['slug' => (string) env('DEMO_SOURCE_SLUG', 'demo')],
            [
                'tenant_id' => $tenant->id,
                'secret_encrypted' => (string) env('DEMO_INBOUND_SECRET', 'demo-inbound-secret'),
                'signature_header' => 'X-Signature',
                'timestamp_header' => 'X-Timestamp',
                'tolerance_seconds' => 300,
                'active' => true,
            ],
        );

        OutboundEndpoint::withoutGlobalScope('tenant')->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'url' => (string) env('DEMO_OUTBOUND_URL', 'http://mock-provider:8080/webhook'),
            ],
            [
                'secret_encrypted' => (string) env('DEMO_OUTBOUND_SECRET', 'demo-outbound-secret'),
                'events' => ['order.paid'],
                'active' => true,
                'consecutive_failures' => 0,
                'circuit_open_until' => null,
            ],
        );
    }
}
