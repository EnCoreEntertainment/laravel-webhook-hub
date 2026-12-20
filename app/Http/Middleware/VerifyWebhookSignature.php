<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\WebhookSource;
use App\Services\SignatureVerifier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyWebhookSignature
{
    public function __construct(private readonly SignatureVerifier $verifier) {}

    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('source');
        $slug = is_string($slug) ? $slug : '';

        $source = WebhookSource::withoutGlobalScope('tenant')
            ->where('slug', $slug)
            ->where('active', true)
            ->first();

        if ($source === null) {
            return response()->json(['message' => 'Webhook source not found.'], 404);
        }

        $request->attributes->set('webhook_source', $source);

        $timestamp = $this->headerValue($request, $source->timestamp_header);

        if (! $this->verifier->isTimestampFresh($timestamp, $source->tolerance_seconds)) {
            Log::warning('inbound webhook rejected: invalid or expired timestamp', [
                'source_id' => $source->id,
                'tenant_id' => $source->tenant_id,
            ]);

            return response()->json(['message' => 'Invalid or expired timestamp.'], 401);
        }

        $signature = $this->headerValue($request, $source->signature_header);
        $rawBody = $request->getContent();

        if (! $this->verifier->verify($source->secret_encrypted, (string) $timestamp, $rawBody, $signature)) {
            Log::warning('inbound webhook rejected: invalid signature', [
                'source_id' => $source->id,
                'tenant_id' => $source->tenant_id,
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        return $next($request);
    }

    private function headerValue(Request $request, string $name): ?string
    {
        $value = $request->header($name);

        if (is_array($value)) {
            $first = $value[0] ?? null;

            return is_string($first) ? $first : null;
        }

        return is_string($value) ? $value : null;
    }
}
