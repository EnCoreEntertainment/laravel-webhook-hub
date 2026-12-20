<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class OutboundWebhookSender
{
    /**
     * @return array{connect_timeout: float, timeout: float, allow_redirects: bool}
     */
    public function clientConfiguration(): array
    {
        return [
            'connect_timeout' => (float) config('webhook-hub.outbound.connect_timeout_seconds', 3),
            'timeout' => (float) config('webhook-hub.outbound.timeout_seconds', 5),
            'allow_redirects' => false,
        ];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{status: int|null, error: string|null, response_ms: int}
     */
    public function send(string $url, string $body, array $headers): array
    {
        $config = $this->clientConfiguration();
        $startedAt = hrtime(true);

        try {
            $response = Http::withHeaders($headers)
                ->withBody($body, 'application/json')
                ->connectTimeout($config['connect_timeout'])
                ->timeout($config['timeout'])
                ->withOptions(['allow_redirects' => $config['allow_redirects']])
                ->send('POST', $url);

            return [
                'status' => $response->status(),
                'error' => null,
                'response_ms' => $this->elapsedMs($startedAt),
            ];
        } catch (ConnectionException $exception) {
            return [
                'status' => null,
                'error' => $exception->getMessage(),
                'response_ms' => $this->elapsedMs($startedAt),
            ];
        } catch (Throwable $exception) {
            return [
                'status' => null,
                'error' => $exception->getMessage(),
                'response_ms' => $this->elapsedMs($startedAt),
            ];
        }
    }

    private function elapsedMs(int $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
