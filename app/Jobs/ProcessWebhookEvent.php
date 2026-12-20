<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Handlers\OrderPaidHandler;
use App\Models\WebhookEvent;
use App\Services\Backoff;
use App\Services\WebhookMetrics;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ProcessWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0;

    public int $timeout = 30;

    public function __construct(public int $eventId)
    {
        $this->onQueue((string) config('webhook-hub.queues.inbound', 'webhooks-in'));
    }

    public function handle(
        OrderPaidHandler $orderPaidHandler,
        Backoff $backoff,
        WebhookMetrics $metrics,
    ): void {
        $event = WebhookEvent::withoutGlobalScope('tenant')->find($this->eventId);

        if ($event === null) {
            return;
        }

        if (in_array($event->status, [WebhookEvent::STATUS_PROCESSED, WebhookEvent::STATUS_IGNORED, WebhookEvent::STATUS_DUPLICATE], true)) {
            return;
        }

        $maxAttempts = $backoff->maxAttempts('inbound');

        if ($event->status === WebhookEvent::STATUS_FAILED && $event->attempts >= $maxAttempts) {
            return;
        }

        Context::add([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'event_type' => $event->event_type,
        ]);

        $event->attempts = $event->attempts + 1;
        $event->status = WebhookEvent::STATUS_PROCESSING;
        $event->last_error = null;
        $event->save();

        $attempt = $event->attempts;
        Context::add(['attempt' => $attempt]);

        try {
            if ($event->event_type === 'order.paid') {
                $orderPaidHandler->handle($event);

                $event->status = WebhookEvent::STATUS_PROCESSED;
                $event->processed_at = now();
                $event->last_error = null;
                $event->save();

                $metrics->inbound('processed');
                Log::info('webhook event processed');
            } else {
                $event->status = WebhookEvent::STATUS_IGNORED;
                $event->processed_at = now();
                $event->last_error = null;
                $event->save();

                $metrics->inbound('ignored');
                Log::info('webhook event ignored: unknown type');
            }
        } catch (Throwable $exception) {
            $error = Str::limit($exception->getMessage() !== '' ? $exception->getMessage() : $exception::class, 1000);

            $event->status = WebhookEvent::STATUS_FAILED;
            $event->last_error = $error;
            $event->processed_at = null;
            $event->save();

            $metrics->inbound('failed');

            Log::error('webhook event processing failed', [
                'exception' => $exception::class,
                'error' => $error,
            ]);

            if ($backoff->shouldRetry($attempt, 'inbound')) {
                $delay = $backoff->delay($attempt, 'inbound');
                Log::warning('webhook event scheduled for retry', ['delay_seconds' => $delay]);
                $this->release($delay);
            } else {
                Log::error('webhook event moved to DLQ after exhausting attempts');
            }
        } finally {
            Context::forget(['tenant_id', 'event_id', 'event_type', 'attempt', 'delivery_id']);
        }
    }

    public function failed(Throwable $exception): void
    {
        WebhookEvent::withoutGlobalScope('tenant')
            ->whereKey($this->eventId)
            ->whereNotIn('status', [WebhookEvent::STATUS_PROCESSED, WebhookEvent::STATUS_IGNORED])
            ->update([
                'status' => WebhookEvent::STATUS_FAILED,
                'last_error' => Str::limit($exception->getMessage(), 1000),
                'updated_at' => now(),
            ]);
    }
}
