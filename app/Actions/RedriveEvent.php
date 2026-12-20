<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Services\AuditLogger;

class RedriveEvent
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(WebhookEvent $event, string $actorType = 'system', ?int $actorId = null): WebhookEvent
    {
        $previousStatus = $event->status;

        $event->forceFill([
            'status' => WebhookEvent::STATUS_QUEUED,
            'attempts' => 0,
            'last_error' => null,
            'processed_at' => null,
        ])->save();

        $this->audit->log(
            'event.redrive',
            WebhookEvent::class,
            $event->id,
            $event->tenant_id,
            $actorType,
            $actorId,
            ['previous_status' => $previousStatus],
        );

        ProcessWebhookEvent::dispatch($event->id)->afterCommit();

        return $event;
    }
}
