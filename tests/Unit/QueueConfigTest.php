<?php

declare(strict_types=1);

function setQueueEnv(string $key, ?string $value): void
{
    if ($value === null) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        return;
    }

    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}

afterEach(function (): void {
    setQueueEnv('WEBHOOK_HUB_QUEUE_INBOUND', null);
    setQueueEnv('WEBHOOK_HUB_QUEUE_OUTBOUND', null);
});

it('defaults queue names to webhooks-in and webhooks-out', function (): void {
    setQueueEnv('WEBHOOK_HUB_QUEUE_INBOUND', null);
    setQueueEnv('WEBHOOK_HUB_QUEUE_OUTBOUND', null);

    $config = require dirname(__DIR__, 2).'/config/webhook-hub.php';

    expect($config['queues'])->toBe([
        'inbound' => 'webhooks-in',
        'outbound' => 'webhooks-out',
    ]);
});

it('reads queue names from environment variables', function (): void {
    setQueueEnv('WEBHOOK_HUB_QUEUE_INBOUND', 'custom-in');
    setQueueEnv('WEBHOOK_HUB_QUEUE_OUTBOUND', 'custom-out');

    $config = require dirname(__DIR__, 2).'/config/webhook-hub.php';

    expect($config['queues'])->toBe([
        'inbound' => 'custom-in',
        'outbound' => 'custom-out',
    ]);
});
