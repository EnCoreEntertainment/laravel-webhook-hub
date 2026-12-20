<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Models\WebhookSource;
use App\Services\WebhookMetrics;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AcceptInboundWebhook
{
    public function __construct(private readonly WebhookMetrics $metrics) {}

    /**
     * Persist a new inbound event idempotently and enqueue processing.
     *
     * @param  array<string, mixed>  $payload
     * @return array{status: string, event: WebhookEvent|null}
     */
    public function handle(
        WebhookSource $source,
        array $payload,
        int $rawSize,
        ?string $requestId = null,
    ): array {
        $externalId = (string) $payload['external_id'];
        $eventType = (string) $payload['type'];
        $now = now();

        try {
            $event = DB::transaction(static function () use ($source, $externalId, $eventType, $payload, $rawSize, $requestId, $now): WebhookEvent {
                $event = WebhookEvent::withoutGlobalScope('tenant')->create([
                    'tenant_id' => $source->tenant_id,
                    'source_id' => $source->id,
                    'external_id' => $externalId,
                    'event_type' => $eventType,
                    'payload' => $payload,
                    'raw_size' => $rawSize,
                    'signature_valid' => true,
                    'status' => WebhookEvent::STATUS_RECEIVED,
                    'attempts' => 0,
                    'last_error' => null,
                    'request_id' => $requestId,
                    'received_at' => $now,
                    'processed_at' => null,
                ]);

                $event->status = WebhookEvent::STATUS_QUEUED;
                $event->save();

                ProcessWebhookEvent::dispatch($event->id)->afterCommit();

                return $event;
            });
        } catch (UniqueConstraintViolationException) {
            $this->metrics->inbound('duplicate');

            $existing = WebhookEvent::withoutGlobalScope('tenant')
                ->where('source_id', $source->id)
                ->where('external_id', $externalId)
                ->first();

            Log::info('duplicate inbound webhook ignored', [
                'source_id' => $source->id,
                'tenant_id' => $source->tenant_id,
                'event_id' => $existing?->id,
            ]);

            return ['status' => 'duplicate', 'event' => $existing];
        }

        $this->metrics->inbound('accepted');

        Log::info('inbound webhook accepted', [
            'source_id' => $source->id,
            'tenant_id' => $source->tenant_id,
            'event_id' => $event->id,
            'event_type' => $eventType,
        ]);

        return ['status' => 'accepted', 'event' => $event];
    }
}
