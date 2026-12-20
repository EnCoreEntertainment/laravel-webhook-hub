<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundDeliveryResource\Pages;

use App\Filament\Resources\OutboundDeliveryResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ListRecords;

class ListOutboundDeliveries extends ListRecords
{
    protected static string $resource = OutboundDeliveryResource::class;

    /**
     * @return array<int, Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
