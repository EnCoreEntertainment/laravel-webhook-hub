<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DeliveryAttempt;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

class CleanupCommand extends Command
{
    protected $signature = 'webhook-hub:cleanup';

    protected $description = 'Delete old terminal webhook events and delivery attempts past retention';

    public function handle(): int
    {
        $days = max(1, (int) config('webhook-hub.retention_days', 30));
        $cutoff = now()->subDays($days);

        $events = WebhookEvent::withoutGlobalScope('tenant')
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('status', [
                WebhookEvent::STATUS_RECEIVED,
                WebhookEvent::STATUS_QUEUED,
                WebhookEvent::STATUS_PROCESSING,
            ])
            ->delete();

        $attempts = DeliveryAttempt::query()
            ->where('started_at', '<', $cutoff)
            ->delete();

        $this->info("Deleted {$events} webhook events and {$attempts} delivery attempts older than {$days} days.");

        return self::SUCCESS;
    }
}
