<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RedriveDelivery;
use App\Models\OutboundDelivery;
use Illuminate\Console\Command;

class RedriveDeliveryCommand extends Command
{
    protected $signature = 'webhook-hub:redrive-delivery {id : Outbound delivery ID}';

    protected $description = 'Reset an outbound delivery and enqueue it for delivery again';

    public function handle(RedriveDelivery $redrive): int
    {
        $id = (int) $this->argument('id');
        $delivery = OutboundDelivery::withoutGlobalScope('tenant')->find($id);

        if ($delivery === null) {
            $this->error("Outbound delivery {$id} not found.");

            return self::FAILURE;
        }

        $redrive->handle($delivery, 'system', null);

        $this->info("Outbound delivery {$delivery->id} queued for redrive.");

        return self::SUCCESS;
    }
}
