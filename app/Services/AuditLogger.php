<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;

class AuditLogger
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function log(
        string $action,
        string $subjectType,
        ?int $subjectId,
        ?int $tenantId,
        string $actorType,
        ?int $actorId,
        array $meta = [],
    ): AuditLog {
        return AuditLog::withoutGlobalScope('tenant')->create([
            'tenant_id' => $tenantId,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'meta' => $meta === [] ? null : $meta,
            'created_at' => now(),
        ]);
    }
}
