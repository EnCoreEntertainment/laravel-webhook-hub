<?php

declare(strict_types=1);

use App\Services\SystemHostResolver;

it('resolves localhost to loopback IPv4 and IPv6 addresses', function (): void {
    $addresses = (new SystemHostResolver)->resolve('localhost');

    expect($addresses)->toContain('127.0.0.1')
        ->and($addresses)->toContain('::1');
});

it('returns an empty list for hosts that cannot be resolved', function (): void {
    expect((new SystemHostResolver)->resolve('does-not-exist.invalid'))->toBe([]);
});
