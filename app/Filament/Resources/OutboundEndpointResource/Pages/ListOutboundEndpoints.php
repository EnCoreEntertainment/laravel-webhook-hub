<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundEndpointResource\Pages;

use App\Filament\Resources\OutboundEndpointResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOutboundEndpoints extends ListRecords
{
    protected static string $resource = OutboundEndpointResource::class;

    /**
     * @return array<int, Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
