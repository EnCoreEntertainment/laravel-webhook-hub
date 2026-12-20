<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\WebhookSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(function (): void {
        Cache::flush();
    })
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/**
 * Build a valid X-Signature header value for the given raw body and timestamp.
 */
function signWebhookBody(string $secret, int $timestamp, string $rawBody): string
{
    return 'sha256='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
}

/**
 * @param  array<string, mixed>  $payload
 * @return array<string, mixed>
 */
function orderPaidPayload(string $externalId, int $amountMinor = 1500, ?string $paidAt = null): array
{
    return [
        'external_id' => $externalId,
        'type' => 'order.paid',
        'data' => [
            'amount_minor' => $amountMinor,
            'paid_at' => $paidAt ?? now()->toIso8601String(),
        ],
    ];
}

/**
 * @param  array<string, mixed>  $payload
 */
function postSignedWebhook(
    TestCase $test,
    WebhookSource $source,
    array $payload,
    ?int $timestamp = null,
    ?string $signature = null,
    ?string $rawBody = null,
    bool $includeSignature = true,
    bool $includeTimestamp = true,
): TestResponse {
    $rawBody ??= json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $timestamp ??= now()->timestamp;

    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    if ($includeTimestamp) {
        $headers['HTTP_'.$source->timestamp_header] = (string) $timestamp;
    }

    if ($includeSignature) {
        $headers['HTTP_'.$source->signature_header] = $signature ?? signWebhookBody($source->secret_encrypted, $timestamp, $rawBody);
    }

    return $test->call('POST', '/webhooks/'.$source->slug, [], [], [], $headers, $rawBody);
}

function apiToken(Tenant $tenant): string
{
    return $tenant->createToken('test')->plainTextToken;
}

/**
 * @param  array<string, string>  $headers
 * @return array<string, string>
 */
function authHeaders(string $token, array $headers = []): array
{
    // The Sanctum RequestGuard caches the resolved user on the guard instance,
    // which lives across multiple test requests in one test method.
    Auth::forgetGuards();

    return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json', ...$headers];
}
