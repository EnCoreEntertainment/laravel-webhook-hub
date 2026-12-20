<?php

declare(strict_types=1);

namespace App\Services;

interface HostResolver
{
    /**
     * Resolve a hostname to a list of IPv4/IPv6 addresses.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
