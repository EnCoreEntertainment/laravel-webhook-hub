<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RedriveEvent;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

class RedriveEventCommand extends Command
{
    protected $signature = 'webhook-hub:redrive-event {id : Webhook event ID}';

    protected $description = 'Reset an inbound event and enqueue it for processing again';

    public function handle(RedriveEvent $redrive): int
    {
        $id = (int) $this->argument('id');
        $event = WebhookEvent::withoutGlobalScope('tenant')->find($id);

        if ($event === null) {
            $this->error("Webhook event {$id} not found.");

            return self::FAILURE;
        }

        $redrive->handle($event, 'system', null);

        $this->info("Webhook event {$event->id} queued for redrive.");

        return self::SUCCESS;
    }
}
