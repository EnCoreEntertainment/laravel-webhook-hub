<?php

declare(strict_types=1);

namespace App\Actions;

use App\Jobs\SendOutboundWebhook;
use App\Models\OutboundDelivery;
use App\Services\AuditLogger;

class RedriveDelivery
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(OutboundDelivery $delivery, string $actorType = 'system', ?int $actorId = null): OutboundDelivery
    {
        $previousStatus = $delivery->status;

        $delivery->forceFill([
            'status' => OutboundDelivery::STATUS_PENDING,
            'attempts' => 0,
            'next_attempt_at' => null,
            'last_response_code' => null,
            'last_error' => null,
            'delivered_at' => null,
        ])->save();

        $this->audit->log(
            'delivery.redrive',
            OutboundDelivery::class,
            $delivery->id,
            $delivery->tenant_id,
            $actorType,
            $actorId,
            ['previous_status' => $previousStatus, 'endpoint_id' => $delivery->endpoint_id],
        );

        SendOutboundWebhook::dispatch($delivery->id)->afterCommit();

        return $delivery;
    }
}
