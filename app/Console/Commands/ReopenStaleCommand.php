<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ProcessWebhookEvent;
use App\Jobs\SendOutboundWebhook;
use App\Models\OutboundDelivery;
use App\Models\WebhookEvent;
use App\Services\Backoff;
use Illuminate\Console\Command;

class ReopenStaleCommand extends Command
{
    protected $signature = 'webhook-hub:reopen-stale';

    protected $description = 'Reopen processing/delivering records stuck longer than the stale threshold';

    public function handle(Backoff $backoff): int
    {
        $minutes = max(1, (int) config('webhook-hub.stale_after_minutes', 10));
        $cutoff = now()->subMinutes($minutes);

        $reopenedEvents = 0;
        $failedEvents = 0;

        $staleEvents = WebhookEvent::withoutGlobalScope('tenant')
            ->where('status', WebhookEvent::STATUS_PROCESSING)
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($staleEvents as $event) {
            if ($event->attempts >= $backoff->maxAttempts('inbound')) {
                $event->status = WebhookEvent::STATUS_FAILED;
                $event->last_error = 'Reopened stale processing event: attempts exhausted.';
                $event->save();
                $failedEvents++;

                continue;
            }

            $event->status = WebhookEvent::STATUS_QUEUED;
            $event->last_error = 'Reopened stale processing event.';
            $event->save();

            ProcessWebhookEvent::dispatch($event->id);
            $reopenedEvents++;
        }

        $reopenedDeliveries = 0;
        $failedDeliveries = 0;

        $staleDeliveries = OutboundDelivery::withoutGlobalScope('tenant')
            ->where('status', OutboundDelivery::STATUS_DELIVERING)
            ->where('updated_at', '<', $cutoff)
            ->get();

        foreach ($staleDeliveries as $delivery) {
            if ($delivery->attempts >= $backoff->maxAttempts('outbound')) {
                $delivery->status = OutboundDelivery::STATUS_DEAD;
                $delivery->last_error = 'Reopened stale delivering delivery: attempts exhausted.';
                $delivery->next_attempt_at = null;
                $delivery->save();
                $failedDeliveries++;

                continue;
            }

            $delivery->status = OutboundDelivery::STATUS_PENDING;
            $delivery->last_error = 'Reopened stale delivering delivery.';
            $delivery->next_attempt_at = now();
            $delivery->save();

            SendOutboundWebhook::dispatch($delivery->id);
            $reopenedDeliveries++;
        }

        $this->info("Reopened {$reopenedEvents} events and {$reopenedDeliveries} deliveries; moved {$failedEvents} events and {$failedDeliveries} deliveries to DLQ.");

        return self::SUCCESS;
    }
}
