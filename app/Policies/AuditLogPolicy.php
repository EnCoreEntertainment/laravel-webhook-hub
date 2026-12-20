<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;

class AuditLogPolicy
{
    public function viewAny(User|Tenant $actor): bool
    {
        return $actor instanceof User && $actor->is_admin;
    }

    public function view(User|Tenant $actor, AuditLog $log): bool
    {
        if ($actor instanceof User) {
            return $actor->is_admin;
        }

        return $actor->id === $log->tenant_id;
    }

    public function create(User|Tenant $actor): bool
    {
        return false;
    }

    public function update(User|Tenant $actor, AuditLog $log): bool
    {
        return false;
    }

    public function delete(User|Tenant $actor, AuditLog $log): bool
    {
        return false;
    }
}
