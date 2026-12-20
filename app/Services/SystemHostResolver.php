<?php

declare(strict_types=1);

namespace App\Services;

class SystemHostResolver implements HostResolver
{
    /**
     * @return list<string>
     */
    public function resolve(string $host): array
    {
        $ips = [];

        $ipv4 = @gethostbynamel($host);

        if (is_array($ipv4)) {
            $ips = array_values(array_filter($ipv4, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        }

        $records = @dns_get_record($host, DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ipv6']) && is_string($record['ipv6']) && filter_var($record['ipv6'], FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique($ips));
    }
}
