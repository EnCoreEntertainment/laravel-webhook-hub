<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AuditLog;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'actor_type' => 'system',
            'actor_id' => null,
            'action' => 'event.redrive',
            'subject_type' => 'App\\Models\\WebhookEvent',
            'subject_id' => null,
            'meta' => ['previous_status' => 'failed'],
            'created_at' => now(),
        ];
    }
}
