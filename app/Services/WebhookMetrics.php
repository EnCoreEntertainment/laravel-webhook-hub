<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OutboundDelivery;
use App\Models\WebhookEvent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Throwable;

class WebhookMetrics
{
    /** @var list<string> */
    private const INBOUND_STATUSES = ['accepted', 'duplicate', 'processed', 'failed', 'ignored'];

    /** @var list<string> */
    private const OUTBOUND_STATUSES = ['delivered', 'failed', 'dead'];

    private const PREFIX = 'webhook-hub:metrics:';

    public function inbound(string $status): void
    {
        $this->increment('webhook_in_total', $status);
    }

    public function outbound(string $status): void
    {
        $this->increment('webhook_out_total', $status);
    }

    public function deliveryAttempt(): void
    {
        $this->increment('delivery_attempts_total');
    }

    public function render(): string
    {
        $lines = [
            '# HELP webhook_in_total Inbound webhook events by resulting status',
            '# TYPE webhook_in_total counter',
        ];

        foreach (self::INBOUND_STATUSES as $status) {
            $lines[] = sprintf('webhook_in_total{status="%s"} %d', $status, $this->read('webhook_in_total', $status));
        }

        $lines[] = '# HELP webhook_out_total Outbound webhook deliveries by status';
        $lines[] = '# TYPE webhook_out_total counter';

        foreach (self::OUTBOUND_STATUSES as $status) {
            $lines[] = sprintf('webhook_out_total{status="%s"} %d', $status, $this->read('webhook_out_total', $status));
        }

        $lines[] = '# HELP delivery_attempts_total Outbound delivery HTTP attempts';
        $lines[] = '# TYPE delivery_attempts_total counter';
        $lines[] = sprintf('delivery_attempts_total %d', $this->read('delivery_attempts_total'));

        $lines[] = '# HELP dlq_size Number of inbound and outbound records in DLQ states';
        $lines[] = '# TYPE dlq_size gauge';
        $lines[] = sprintf('dlq_size %d', $this->dlqSize());

        $lines[] = '# HELP queue_size Number of ready jobs in webhook queues';
        $lines[] = '# TYPE queue_size gauge';
        $lines[] = sprintf('queue_size{queue="%s"} %d', (string) config('webhook-hub.queues.inbound'), $this->queueSize((string) config('webhook-hub.queues.inbound')));
        $lines[] = sprintf('queue_size{queue="%s"} %d', (string) config('webhook-hub.queues.outbound'), $this->queueSize((string) config('webhook-hub.queues.outbound')));

        return implode("\n", $lines)."\n";
    }

    private function increment(string $metric, string $label = ''): void
    {
        $key = self::PREFIX.$metric.($label !== '' ? ':'.$label : '');
        Cache::increment($key);
    }

    private function read(string $metric, string $label = ''): int
    {
        $key = self::PREFIX.$metric.($label !== '' ? ':'.$label : '');
        $value = Cache::get($key, 0);

        return is_numeric($value) ? (int) $value : 0;
    }

    private function dlqSize(): int
    {
        $inbound = WebhookEvent::withoutGlobalScope('tenant')
            ->where('status', WebhookEvent::STATUS_FAILED)
            ->count();

        $outbound = OutboundDelivery::withoutGlobalScope('tenant')
            ->whereIn('status', OutboundDelivery::DLQ_STATUSES)
            ->count();

        return $inbound + $outbound;
    }

    private function queueSize(string $queue): int
    {
        try {
            return (int) Queue::connection()->size($queue);
        } catch (Throwable) {
            return 0;
        }
    }
}
