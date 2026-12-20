<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundEndpointResource\Pages;

use App\Filament\Resources\OutboundEndpointResource;
use App\Models\OutboundEndpoint;
use App\Services\AuditLogger;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateOutboundEndpoint extends CreateRecord
{
    protected static string $resource = OutboundEndpointResource::class;

    private ?string $plainSecret = null;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->plainSecret = OutboundEndpoint::generateSecret();
        $data['secret_encrypted'] = $this->plainSecret;

        return $data;
    }

    protected function afterCreate(): void
    {
        $record = $this->getRecord();

        if (! $record instanceof OutboundEndpoint) {
            return;
        }

        app(AuditLogger::class)->log(
            'endpoint.created',
            OutboundEndpoint::class,
            $record->id,
            $record->tenant_id,
            'user',
            OutboundEndpointResource::actorId(),
            [
                'url' => $record->url,
                'events' => $record->events,
                'active' => $record->active,
            ],
        );

        if ($this->plainSecret !== null) {
            Notification::make()
                ->title('Outbound endpoint created')
                ->body('Signing secret (shown once): '.$this->plainSecret)
                ->persistent()
                ->success()
                ->send();

            $this->plainSecret = null;
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
