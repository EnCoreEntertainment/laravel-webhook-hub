<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\SsrfBlockedException;
use App\Models\DeliveryAttempt;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use App\Services\Backoff;
use App\Services\CircuitBreaker;
use App\Services\DeliverySigner;
use App\Services\OutboundWebhookSender;
use App\Services\SsrfGuard;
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

class SendOutboundWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 0;

    public int $timeout = 30;

    public function __construct(public int $deliveryId)
    {
        $this->onQueue((string) config('webhook-hub.queues.outbound', 'webhooks-out'));
    }

    public function handle(
        DeliverySigner $signer,
        SsrfGuard $ssrf,
        CircuitBreaker $circuit,
        OutboundWebhookSender $sender,
        Backoff $backoff,
        WebhookMetrics $metrics,
    ): void {
        $delivery = OutboundDelivery::withoutGlobalScope('tenant')->find($this->deliveryId);

        if ($delivery === null) {
            return;
        }

        if (in_array($delivery->status, [
            OutboundDelivery::STATUS_DELIVERED,
            OutboundDelivery::STATUS_FAILED,
            OutboundDelivery::STATUS_DEAD,
        ], true)) {
            return;
        }

        $maxAttempts = $backoff->maxAttempts('outbound');

        if ($delivery->attempts >= $maxAttempts) {
            $delivery->status = OutboundDelivery::STATUS_DEAD;
            $delivery->next_attempt_at = null;
            $delivery->save();

            return;
        }

        $endpoint = OutboundEndpoint::withoutGlobalScope('tenant')->find($delivery->endpoint_id);

        if ($endpoint === null) {
            return;
        }

        Context::add([
            'tenant_id' => $delivery->tenant_id,
            'delivery_id' => $delivery->id,
            'event_type' => $delivery->event_type,
            'endpoint_id' => $endpoint->id,
            'attempt' => $delivery->attempts + 1,
        ]);

        try {
            if (! $endpoint->active) {
                $this->markTerminalFailure($delivery, 'Endpoint is inactive.', null);
                Log::warning('outbound delivery aborted: endpoint inactive');
                $metrics->outbound('failed');

                return;
            }

            try {
                $ssrf->assertAllowed($endpoint->url);
            } catch (SsrfBlockedException $exception) {
                $attemptNumber = $delivery->attempts + 1;
                $now = now();

                DeliveryAttempt::create([
                    'delivery_id' => $delivery->id,
                    'attempt' => $attemptNumber,
                    'status_code' => null,
                    'response_ms' => 0,
                    'error' => Str::limit($exception->getMessage(), 1000),
                    'started_at' => $now,
                    'finished_at' => $now,
                ]);

                $delivery->attempts = $attemptNumber;
                $this->markTerminalFailure($delivery, $exception->getMessage(), null);
                $metrics->outbound('failed');

                Log::warning('outbound delivery blocked by SSRF guard', ['error' => $exception->getMessage()]);

                return;
            }

            $decision = $circuit->tryAcquire($endpoint);

            if (! $decision['allowed']) {
                $retryAfter = max(1, $decision['retry_after']);
                $delivery->status = OutboundDelivery::STATUS_PENDING;
                $delivery->next_attempt_at = now()->addSeconds($retryAfter);
                $delivery->save();

                Log::info('outbound delivery postponed: circuit breaker open', ['retry_after' => $retryAfter]);
                $this->release($retryAfter);

                return;
            }

            $this->deliver($delivery, $endpoint, $signer, $sender, $circuit, $backoff, $metrics);
        } finally {
            Context::forget(['tenant_id', 'delivery_id', 'event_type', 'endpoint_id', 'attempt']);
        }
    }

    private function deliver(
        OutboundDelivery $delivery,
        OutboundEndpoint $endpoint,
        DeliverySigner $signer,
        OutboundWebhookSender $sender,
        CircuitBreaker $circuit,
        Backoff $backoff,
        WebhookMetrics $metrics,
    ): void {
        $attemptNumber = $delivery->attempts + 1;
        $maxAttempts = $backoff->maxAttempts('outbound');

        $delivery->attempts = $attemptNumber;
        $delivery->status = OutboundDelivery::STATUS_DELIVERING;
        $delivery->next_attempt_at = null;
        $delivery->save();

        Context::add(['attempt' => $attemptNumber]);

        $attempt = DeliveryAttempt::create([
            'delivery_id' => $delivery->id,
            'attempt' => $attemptNumber,
            'started_at' => now(),
        ]);

        try {
            $body = json_encode($delivery->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $headers = $signer->headers($delivery, $endpoint->secret_encrypted, $body);
            $result = $sender->send($endpoint->url, $body, $headers);
        } catch (Throwable $exception) {
            $circuit->releaseProbe($endpoint);

            $attempt->fill([
                'error' => Str::limit($exception->getMessage(), 1000),
                'finished_at' => now(),
            ])->save();

            $this->markTerminalFailure($delivery, 'Delivery failed before request: '.$exception->getMessage(), null);
            $metrics->outbound('failed');

            Log::error('outbound delivery failed before request', [
                'exception' => $exception::class,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $finishedAt = now();
        $status = $result['status'];
        $isSuccess = $status !== null && $status >= 200 && $status < 300;
        $isRetryable = $status === null || $status === 408 || $status === 429 || ($status >= 500 && $status <= 599);
        $attemptError = $isSuccess
            ? null
            : ($status !== null ? "HTTP {$status}" : ($result['error'] ?? 'Network error'));

        $attempt->status_code = $status;
        $attempt->response_ms = $result['response_ms'];
        $attempt->error = $attemptError !== null ? Str::limit($attemptError, 1000) : null;
        $attempt->finished_at = $finishedAt;
        $attempt->save();

        $metrics->deliveryAttempt();

        if ($isSuccess) {
            $delivery->status = OutboundDelivery::STATUS_DELIVERED;
            $delivery->last_response_code = $status;
            $delivery->last_error = null;
            $delivery->next_attempt_at = null;
            $delivery->delivered_at = $finishedAt;
            $delivery->save();

            $circuit->finish($endpoint, true);
            $metrics->outbound('delivered');

            Log::info('outbound delivery succeeded', [
                'status_code' => $status,
                'response_ms' => $result['response_ms'],
            ]);

            return;
        }

        $delivery->last_response_code = $status;
        $delivery->last_error = Str::limit((string) $attemptError, 1000);

        $circuit->finish($endpoint, false);

        if (! $isRetryable) {
            $delivery->status = OutboundDelivery::STATUS_FAILED;
            $delivery->next_attempt_at = null;
            $delivery->save();

            $metrics->outbound('failed');

            Log::warning('outbound delivery failed permanently', [
                'status_code' => $status,
                'error' => $attemptError,
            ]);

            return;
        }

        if ($attemptNumber >= $maxAttempts) {
            $delivery->status = OutboundDelivery::STATUS_DEAD;
            $delivery->next_attempt_at = null;
            $delivery->save();

            $metrics->outbound('dead');

            Log::error('outbound delivery moved to DLQ after exhausting attempts', [
                'status_code' => $status,
                'error' => $attemptError,
            ]);

            return;
        }

        $delay = $backoff->delay($attemptNumber, 'outbound');

        $delivery->status = OutboundDelivery::STATUS_PENDING;
        $delivery->next_attempt_at = now()->addSeconds($delay);
        $delivery->save();

        Log::warning('outbound delivery scheduled for retry', [
            'status_code' => $status,
            'error' => $attemptError,
            'delay_seconds' => $delay,
        ]);

        $this->release($delay);
    }

    private function markTerminalFailure(OutboundDelivery $delivery, string $error, ?int $statusCode): void
    {
        $delivery->status = OutboundDelivery::STATUS_FAILED;
        $delivery->last_response_code = $statusCode;
        $delivery->last_error = Str::limit($error, 1000);
        $delivery->next_attempt_at = null;
        $delivery->save();
    }

    public function failed(Throwable $exception): void
    {
        $delivery = OutboundDelivery::withoutGlobalScope('tenant')->find($this->deliveryId);

        if ($delivery === null || in_array($delivery->status, [
            OutboundDelivery::STATUS_DELIVERED,
            OutboundDelivery::STATUS_FAILED,
            OutboundDelivery::STATUS_DEAD,
        ], true)) {
            return;
        }

        $delivery->status = OutboundDelivery::STATUS_PENDING;
        $delivery->last_error = Str::limit($exception->getMessage(), 1000);
        $delivery->next_attempt_at = now();
        $delivery->save();
    }
}
