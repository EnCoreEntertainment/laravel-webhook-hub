<?php

declare(strict_types=1);

use App\Exceptions\SsrfBlockedException;
use App\Services\HostResolver;
use App\Services\SsrfGuard;

function guardWithResolver(array $resolved): SsrfGuard
{
    $resolver = new class($resolved) implements HostResolver
    {
        /**
         * @param  array<string, list<string>>  $resolved
         */
        public function __construct(private readonly array $resolved) {}

        public function resolve(string $host): array
        {
            return $this->resolved[$host] ?? [];
        }
    };

    return new SsrfGuard($resolver);
}

it('allows public literal addresses and returns the validated IPs', function (): void {
    $guard = guardWithResolver([]);

    expect($guard->assertAllowed('https://93.184.216.34/webhook'))->toBe(['93.184.216.34'])
        ->and($guard->assertAllowed('http://1.1.1.1/hook'))->toBe(['1.1.1.1'])
        ->and($guard->assertAllowed('https://[2606:4700:4700::1111]/hook'))->toBe(['2606:4700:4700::1111']);
});

it('blocks private, loopback, link-local and reserved IPv4/IPv6 addresses', function (string $url): void {
    $guard = guardWithResolver([]);

    expect(fn () => $guard->assertAllowed($url))->toThrow(SsrfBlockedException::class);
})->with([
    'loopback' => ['http://127.0.0.1/hook'],
    'loopback other' => ['http://127.1.2.3/hook'],
    'private 10/8' => ['http://10.0.0.5/hook'],
    'private 172.16/12' => ['http://172.16.5.4/hook'],
    'private 192.168/16' => ['http://192.168.1.10/hook'],
    'link-local metadata' => ['http://169.254.169.254/latest/meta-data'],
    'cgnat' => ['http://100.64.0.1/hook'],
    'unspecified' => ['http://0.0.0.0/hook'],
    'multicast' => ['http://224.0.0.1/hook'],
    'ipv6 loopback' => ['http://[::1]/hook'],
    'ipv6 unique local' => ['http://[fc00::1]/hook'],
    'ipv6 link local' => ['http://[fe80::1]/hook'],
    'ipv6 mapped loopback' => ['http://[::ffff:127.0.0.1]/hook'],
    'ipv6 mapped private' => ['http://[::ffff:10.0.0.1]/hook'],
]);

it('blocks non-http schemes, credentials, malformed and empty URLs', function (string $url): void {
    $guard = guardWithResolver([]);

    expect(fn () => $guard->assertAllowed($url))->toThrow(SsrfBlockedException::class);
})->with([
    'file' => ['file:///etc/passwd'],
    'ftp' => ['ftp://93.184.216.34/file'],
    'gopher' => ['gopher://93.184.216.34/_x'],
    'credentials' => ['http://user:pass@93.184.216.34/hook'],
    'no scheme' => ['93.184.216.34/hook'],
    'empty' => [''],
    'malformed' => ['http://'],
]);

it('resolves hostnames and blocks them when any resolved IP is private', function (): void {
    $guard = guardWithResolver([
        'public.example' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        'internal.example' => ['10.1.2.3'],
        'mixed.example' => ['93.184.216.34', '192.168.0.5'],
    ]);

    expect($guard->assertAllowed('https://public.example/hook'))
        ->toBe(['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

    expect(fn () => $guard->assertAllowed('https://internal.example/hook'))->toThrow(SsrfBlockedException::class)
        ->and(fn () => $guard->assertAllowed('https://mixed.example/hook'))->toThrow(SsrfBlockedException::class)
        ->and(fn () => $guard->assertAllowed('https://unresolved.example/hook'))->toThrow(SsrfBlockedException::class);
});

it('allows private addresses when the explicit dev flag is enabled', function (): void {
    config(['webhook-hub.ssrf.allow_private' => true, 'webhook-hub.ssrf.allowed_hosts' => []]);
    $guard = guardWithResolver(['mock-provider' => ['172.18.0.5']]);

    expect($guard->assertAllowed('http://127.0.0.1:8080/hook'))->toBe(['127.0.0.1'])
        ->and($guard->assertAllowed('http://mock-provider:8080/webhook'))->toBe(['172.18.0.5'])
        ->and($guard->assertAllowed('http://169.254.169.254/latest/meta-data'))->toBe(['169.254.169.254']);
});

it('restricts private addresses to the allowlist when both flag and allowlist are configured', function (): void {
    config([
        'webhook-hub.ssrf.allow_private' => true,
        'webhook-hub.ssrf.allowed_hosts' => ['mock-provider'],
    ]);
    $guard = guardWithResolver(['mock-provider' => ['172.18.0.5']]);

    expect($guard->assertAllowed('http://mock-provider:8080/webhook'))->toBe(['172.18.0.5'])
        ->and(fn () => $guard->assertAllowed('http://127.0.0.1:8080/hook'))->toThrow(SsrfBlockedException::class)
        ->and(fn () => $guard->assertAllowed('http://10.0.0.1/hook'))->toThrow(SsrfBlockedException::class)
        ->and(fn () => $guard->assertAllowed('http://169.254.169.254/latest/meta-data'))->toThrow(SsrfBlockedException::class);
});

it('does not apply the private-host allowlist to public addresses', function (): void {
    config([
        'webhook-hub.ssrf.allow_private' => true,
        'webhook-hub.ssrf.allowed_hosts' => ['mock-provider'],
    ]);
    $guard = guardWithResolver([]);

    expect($guard->assertAllowed('https://93.184.216.34/webhook'))->toBe(['93.184.216.34']);
});
