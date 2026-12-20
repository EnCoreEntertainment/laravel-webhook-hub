<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundEndpointResource\Pages;

use App\Filament\Resources\OutboundEndpointResource;
use App\Models\OutboundEndpoint;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditOutboundEndpoint extends EditRecord
{
    protected static string $resource = OutboundEndpointResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->using(static function (OutboundEndpoint $record): bool {
                    return OutboundEndpointResource::deleteEndpoint($record);
                }),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
