<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SsrfBlockedException;

class SsrfGuard
{
    /**
     * IPv4 ranges that must never be reached by outbound webhooks unless the
     * explicit development flag is enabled.
     *
     * @var list<string>
     */
    private const BLOCKED_IPV4_RANGES = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /**
     * @var list<string>
     */
    private const BLOCKED_IPV6_RANGES = [
        '::/128',
        '::1/128',
        '64:ff9b::/96',
        '100::/64',
        '2001:db8::/32',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
    ];

    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @return list<string> The resolved IP addresses that were validated.
     *
     * @throws SsrfBlockedException
     */
    public function assertAllowed(string $url): array
    {
        $url = trim($url);

        if ($url === '') {
            throw new SsrfBlockedException('URL is empty.');
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw new SsrfBlockedException('URL is malformed.');
        }

        $scheme = strtolower((string) $parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new SsrfBlockedException('Only http and https URLs are allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new SsrfBlockedException('URL credentials are not allowed.');
        }

        $host = trim((string) $parts['host'], '[]');

        if ($host === '') {
            throw new SsrfBlockedException('URL host is missing.');
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : $this->resolver->resolve($host);

        if ($ips === []) {
            throw new SsrfBlockedException("Unable to resolve host \"{$host}\".");
        }

        $allowPrivate = (bool) config('webhook-hub.ssrf.allow_private', false);
        $allowedHosts = config('webhook-hub.ssrf.allowed_hosts', []);
        $allowedHosts = is_array($allowedHosts) ? array_map('strval', $allowedHosts) : [];
        $hostAllowed = in_array(strtolower($host), $allowedHosts, true);

        foreach ($ips as $ip) {
            if (! $this->isBlockedIp($ip)) {
                continue;
            }

            if (! $allowPrivate) {
                throw new SsrfBlockedException("Address {$ip} is private or reserved and is blocked.");
            }

            if ($allowedHosts !== [] && ! $hostAllowed) {
                throw new SsrfBlockedException("Host \"{$host}\" is not in SSRF_ALLOWED_HOSTS.");
            }
        }

        return array_values($ips);
    }

    public function isBlockedIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $this->matchesAnyCidr($ip, self::BLOCKED_IPV4_RANGES);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = inet_pton($ip);

            if ($packed === false) {
                return true;
            }

            // IPv4-mapped IPv6 addresses (::ffff:a.b.c.d and ::ffff:xxxx:xxxx).
            if (substr($packed, 0, 10) === str_repeat("\0", 10) && substr($packed, 10, 2) === "\xff\xff") {
                $embedded = long2ip((int) unpack('N', substr($packed, 12, 4))[1]);

                return $this->isBlockedIp($embedded);
            }

            // Deprecated IPv4-compatible addresses (::a.b.c.d).
            if (substr($packed, 0, 12) === str_repeat("\0", 12)) {
                return true;
            }

            return $this->matchesAnyCidr($ip, self::BLOCKED_IPV6_RANGES);
        }

        return true;
    }

    /**
     * @param  list<string>  $cidrs
     */
    private function matchesAnyCidr(string $ip, array $cidrs): bool
    {
        $packed = inet_pton($ip);

        if ($packed === false) {
            return true;
        }

        foreach ($cidrs as $cidr) {
            [$network, $bits] = explode('/', $cidr, 2);
            $networkPacked = inet_pton($network);

            if ($networkPacked === false || strlen($networkPacked) !== strlen($packed)) {
                continue;
            }

            if ($this->cidrMatch($packed, $networkPacked, (int) $bits)) {
                return true;
            }
        }

        return false;
    }

    private function cidrMatch(string $packed, string $networkPacked, int $bits): bool
    {
        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && substr($packed, 0, $fullBytes) !== substr($networkPacked, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($packed[$fullBytes]) & $mask) === (ord($networkPacked[$fullBytes]) & $mask);
    }
}
