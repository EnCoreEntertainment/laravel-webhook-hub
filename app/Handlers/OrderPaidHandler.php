<?php

declare(strict_types=1);

namespace App\Handlers;

use App\Actions\DispatchOutboundEvent;
use App\Models\Order;
use App\Models\WebhookEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class OrderPaidHandler
{
    public function __construct(private readonly DispatchOutboundEvent $dispatcher) {}

    public function handle(WebhookEvent $event): void
    {
        $payload = $event->payload;
        $data = $payload['data'] ?? null;

        if (! is_array($data)) {
            throw new RuntimeException('order.paid payload is missing data object.');
        }

        if (! array_key_exists('amount_minor', $data)) {
            throw new RuntimeException('order.paid payload is missing data.amount_minor.');
        }

        $amount = $data['amount_minor'];

        if (is_string($amount) && ctype_digit($amount)) {
            $amount = (int) $amount;
        }

        if (! is_int($amount) || $amount < 0) {
            throw new RuntimeException('order.paid data.amount_minor must be a non-negative integer.');
        }

        $paidAt = $this->parsePaidAt($data['paid_at'] ?? null);

        DB::transaction(function () use ($event, $amount, $paidAt): void {
            Order::withoutGlobalScope('tenant')->updateOrCreate(
                [
                    'tenant_id' => $event->tenant_id,
                    'external_id' => $event->external_id,
                ],
                [
                    'status' => 'paid',
                    'amount_minor' => $amount,
                    'paid_at' => $paidAt,
                ],
            );

            $this->dispatcher->handle($event, 'order.paid', [
                'external_id' => $event->external_id,
                'status' => 'paid',
                'amount_minor' => $amount,
                'paid_at' => $paidAt->toIso8601String(),
            ]);
        });
    }

    private function parsePaidAt(mixed $value): CarbonInterface
    {
        if ($value === null || $value === '') {
            return now();
        }

        if (! is_string($value)) {
            throw new RuntimeException('order.paid data.paid_at must be an ISO-8601 string.');
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable $exception) {
            throw new RuntimeException('order.paid data.paid_at is not a valid date.', 0, $exception);
        }
    }
}
