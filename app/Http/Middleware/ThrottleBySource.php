<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\WebhookSource;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class ThrottleBySource
{
    public function handle(Request $request, Closure $next): Response
    {
        $source = $request->attributes->get('webhook_source');

        if (! $source instanceof WebhookSource) {
            return $next($request);
        }

        $limit = max(1, (int) config('webhook-hub.inbound.rate_limit_per_minute', 120));
        $key = 'webhook-source:'.$source->id;

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            $retryAfter = max(1, RateLimiter::availableIn($key));

            return response()->json(
                ['message' => 'Too many requests.'],
                429,
                [
                    'Retry-After' => (string) $retryAfter,
                    'X-RateLimit-Limit' => (string) $limit,
                    'X-RateLimit-Remaining' => '0',
                ],
            );
        }

        RateLimiter::hit($key, 60);

        $response = $next($request);
        $remaining = max(0, $limit - RateLimiter::attempts($key));
        $response->headers->set('X-RateLimit-Limit', (string) $limit);
        $response->headers->set('X-RateLimit-Remaining', (string) $remaining);

        return $response;
    }
}
