<?php

declare(strict_types=1);

namespace App\Support;

use Closure;

/**
 * Holds the tenant id for the current request/job so that global scopes can
 * isolate tenant-owned records. Admin and queue contexts leave it null.
 */
final class TenantContext
{
    private ?int $tenantId = null;

    public function set(?int $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function id(): ?int
    {
        return $this->tenantId;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(?int $tenantId, Closure $callback): mixed
    {
        $previous = $this->tenantId;
        $this->tenantId = $tenantId;

        try {
            return $callback();
        } finally {
            $this->tenantId = $previous;
        }
    }

    public function clear(): void
    {
        $this->tenantId = null;
    }
}
