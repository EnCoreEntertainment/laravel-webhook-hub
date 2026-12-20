<?php

declare(strict_types=1);

use App\Services\SignatureVerifier;

beforeEach(function (): void {
    $this->verifier = new SignatureVerifier;
});

it('accepts timestamps inside the tolerance window including the boundary', function (): void {
    $now = 1_700_000_000;

    expect($this->verifier->isTimestampFresh($now, 300, $now))->toBeTrue()
        ->and($this->verifier->isTimestampFresh($now + 300, 300, $now))->toBeTrue()
        ->and($this->verifier->isTimestampFresh($now - 300, 300, $now))->toBeTrue()
        ->and($this->verifier->isTimestampFresh((string) ($now + 299), 300, $now))->toBeTrue();
});

it('rejects timestamps outside the tolerance window', function (): void {
    $now = 1_700_000_000;

    expect($this->verifier->isTimestampFresh($now + 301, 300, $now))->toBeFalse()
        ->and($this->verifier->isTimestampFresh($now - 301, 300, $now))->toBeFalse();
});

it('rejects missing, empty and non-numeric timestamps', function (?string $timestamp): void {
    expect($this->verifier->isTimestampFresh($timestamp, 300, 1_700_000_000))->toBeFalse();
})->with([
    'null' => [null],
    'empty' => [''],
    'text' => ['abc'],
    'float' => ['1700000000.5'],
    'negative' => ['-1700000000'],
]);

it('signs with HMAC-SHA256 over timestamp dot raw body', function (): void {
    $signature = $this->verifier->sign('secret', '1700000000', '{"a":1}');

    expect($signature)->toBe(hash_hmac('sha256', '1700000000.{"a":1}', 'secret'))
        ->and(strlen($signature))->toBe(64)
        ->and(ctype_xdigit($signature))->toBeTrue();
});

it('verifies hex and sha256-prefixed signatures', function (): void {
    $timestamp = '1700000000';
    $body = '{"hello":"world"}';
    $hex = hash_hmac('sha256', $timestamp.'.'.$body, 'secret');

    expect($this->verifier->verify('secret', $timestamp, $body, $hex))->toBeTrue()
        ->and($this->verifier->verify('secret', $timestamp, $body, 'sha256='.$hex))->toBeTrue()
        ->and($this->verifier->verify('secret', $timestamp, $body, 'sha256='.strtoupper($hex)))->toBeTrue()
        ->and($this->verifier->verify('secret', $timestamp, $body, '  SHA256='.$hex.'  '))->toBeTrue();
});

it('rejects wrong secrets, modified bodies and malformed signatures', function (): void {
    $timestamp = '1700000000';
    $body = '{"hello":"world"}';
    $hex = hash_hmac('sha256', $timestamp.'.'.$body, 'secret');

    expect($this->verifier->verify('other-secret', $timestamp, $body, $hex))->toBeFalse()
        ->and($this->verifier->verify('secret', $timestamp, $body.' ', $hex))->toBeFalse()
        ->and($this->verifier->verify('secret', '1700000001', $body, $hex))->toBeFalse()
        ->and($this->verifier->verify('secret', $timestamp, $body, null))->toBeFalse()
        ->and($this->verifier->verify('secret', $timestamp, $body, ''))->toBeFalse()
        ->and($this->verifier->verify('secret', $timestamp, $body, 'sha256='))->toBeFalse()
        ->and($this->verifier->verify('secret', $timestamp, $body, 'not-hex'))->toBeFalse();
});
