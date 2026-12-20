<?php

declare(strict_types=1);

namespace App\Services;

class SignatureVerifier
{
    public function isTimestampFresh(string|int|null $timestamp, int $toleranceSeconds, ?int $now = null): bool
    {
        if ($timestamp === null || $timestamp === '' || ! ctype_digit((string) $timestamp)) {
            return false;
        }

        $now ??= now()->timestamp;
        $timestamp = (int) $timestamp;

        return abs($now - $timestamp) <= $toleranceSeconds;
    }

    public function sign(string $secret, string $timestamp, string $rawBody): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }

    public function verify(string $secret, string $timestamp, string $rawBody, ?string $signature): bool
    {
        if ($signature === null || trim($signature) === '') {
            return false;
        }

        $provided = strtolower(trim($signature));

        if (str_starts_with($provided, 'sha256=')) {
            $provided = substr($provided, 7);
        }

        if ($provided === '' || ! ctype_xdigit($provided)) {
            return false;
        }

        return hash_equals($this->sign($secret, $timestamp, $rawBody), $provided);
    }
}
