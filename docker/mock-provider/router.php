<?php

declare(strict_types=1);

/**
 * Tiny mock webhook receiver for the demo and integration tests.
 *
 * Routes:
 *   POST /webhook   - record the request, verify X-Webhook-Signature, respond with the configured status
 *   GET  /received  - list recorded deliveries (headers, body, signature validity)
 *   POST /control   - configure response status/delay ({"status": 500, "delay_ms": 0})
 *   POST /reset     - reset state and received list
 *   GET  /health    - liveness probe
 */
$stateFile = getenv('MOCK_PROVIDER_STATE_FILE') ?: sys_get_temp_dir().'/mock-provider-state.json';
$secret = getenv('MOCK_PROVIDER_SECRET') ?: 'demo-outbound-secret';

/**
 * @return array{status: int, delay_ms: int, received: list<array<string, mixed>>}
 */
function defaultState(): array
{
    return ['status' => 200, 'delay_ms' => 0, 'received' => []];
}

/**
 * @param  callable(array{status: int, delay_ms: int, received: list<array<string, mixed>>}): array{status: int, delay_ms: int, received: list<array<string, mixed>>}  $mutator
 * @return array{status: int, delay_ms: int, received: list<array<string, mixed>>}
 */
function withState(string $file, callable $mutator): array
{
    $handle = fopen($file, 'c+');
    if ($handle === false) {
        throw new RuntimeException('Unable to open mock provider state file');
    }

    try {
        flock($handle, LOCK_EX);
        $raw = stream_get_contents($handle);
        $state = defaultState();

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $state = [
                    'status' => (int) ($decoded['status'] ?? 200),
                    'delay_ms' => (int) ($decoded['delay_ms'] ?? 0),
                    'received' => is_array($decoded['received'] ?? null) ? $decoded['received'] : [],
                ];
            }
        }

        $state = $mutator($state);

        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        fflush($handle);
        flock($handle, LOCK_UN);

        return $state;
    } finally {
        fclose($handle);
    }
}

/**
 * @return array<string, string>
 */
function requestHeaders(): array
{
    $headers = [];

    foreach ($_SERVER as $key => $value) {
        if (! is_string($value)) {
            continue;
        }

        if (str_starts_with($key, 'HTTP_')) {
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
            $headers[$name] = $value;
        } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $key))));
            $headers[$name] = $value;
        }
    }

    return $headers;
}

/**
 * @param  array<string, string>  $headers
 */
function headerValue(array $headers, string $name): ?string
{
    foreach ($headers as $key => $value) {
        if (strcasecmp($key, $name) === 0) {
            return $value;
        }
    }

    return null;
}

/**
 * @return array<string, mixed>
 */
function requestPayload(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $decoded = json_decode($raw, true);

    if (is_array($decoded)) {
        return $decoded;
    }

    return $_POST;
}

function jsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$rawBody = file_get_contents('php://input') ?: '';
$headers = requestHeaders();

if ($path === '/health' && $method === 'GET') {
    $state = withState($stateFile, static fn (array $state): array => $state);
    jsonResponse(200, [
        'status' => 'ok',
        'mode_status' => $state['status'],
        'delay_ms' => $state['delay_ms'],
        'received_count' => count($state['received']),
    ]);

    return;
}

if ($path === '/control' && in_array($method, ['POST', 'GET', 'PUT'], true)) {
    $input = requestPayload();
    if (isset($_GET['status'])) {
        $input['status'] = $_GET['status'];
    }
    if (isset($_GET['delay_ms'])) {
        $input['delay_ms'] = $_GET['delay_ms'];
    }

    $state = withState($stateFile, static function (array $state) use ($input): array {
        if (isset($input['status'])) {
            $status = (int) $input['status'];
            if ($status < 100 || $status > 599) {
                $status = 200;
            }
            $state['status'] = $status;
        }
        if (isset($input['delay_ms'])) {
            $state['delay_ms'] = max(0, min(60000, (int) $input['delay_ms']));
        }

        return $state;
    });

    jsonResponse(200, [
        'status' => $state['status'],
        'delay_ms' => $state['delay_ms'],
        'received_count' => count($state['received']),
    ]);

    return;
}

if ($path === '/reset' && $method === 'POST') {
    $state = withState($stateFile, static fn (array $state): array => defaultState());
    jsonResponse(200, ['status' => $state['status'], 'received_count' => 0]);

    return;
}

if ($path === '/received' && $method === 'GET') {
    $state = withState($stateFile, static fn (array $state): array => $state);
    jsonResponse(200, [
        'count' => count($state['received']),
        'received' => $state['received'],
    ]);

    return;
}

if ($path === '/webhook' && $method === 'POST') {
    $timestamp = headerValue($headers, 'X-Webhook-Timestamp');
    $signature = headerValue($headers, 'X-Webhook-Signature');
    $signatureValid = false;

    if ($timestamp !== null && $signature !== null) {
        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
        $provided = preg_replace('/^sha256=/i', '', $signature) ?? $signature;
        $signatureValid = hash_equals($expected, strtolower($provided));
    }

    $responseStatus = 200;
    $delayMs = 0;

    $state = withState($stateFile, static function (array $state) use ($headers, $rawBody, $signatureValid, &$responseStatus, &$delayMs): array {
        $responseStatus = $state['status'];
        $delayMs = $state['delay_ms'];

        $state['received'][] = [
            'received_at' => gmdate('c'),
            'headers' => $headers,
            'body' => $rawBody,
            'body_json' => json_decode($rawBody, true),
            'signature_valid' => $signatureValid,
            'response_status' => $responseStatus,
        ];

        return $state;
    });

    file_put_contents(
        'php://stderr',
        json_encode([
            'component' => 'mock-provider',
            'path' => $path,
            'webhook_id' => headerValue($headers, 'X-Webhook-Id'),
            'signature' => headerValue($headers, 'X-Webhook-Signature'),
            'signature_valid' => $signatureValid,
            'response_status' => $responseStatus,
            'received_count' => count($state['received']),
        ])."\n",
    );

    if ($delayMs > 0) {
        usleep($delayMs * 1000);
    }

    if ($responseStatus >= 300 && $responseStatus < 400) {
        header('Location: http://127.0.0.1/redirected');
    }

    jsonResponse($responseStatus, [
        'received' => true,
        'signature_valid' => $signatureValid,
        'status' => $responseStatus,
    ]);

    return;
}

jsonResponse(404, ['error' => 'not_found', 'path' => $path]);
