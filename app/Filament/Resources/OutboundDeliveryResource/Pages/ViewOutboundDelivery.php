<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundDeliveryResource\Pages;

use App\Actions\RedriveDelivery;
use App\Filament\Resources\OutboundDeliveryResource;
use App\Models\OutboundDelivery;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewOutboundDelivery extends ViewRecord
{
    protected static string $resource = OutboundDeliveryResource::class;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('redrive')
                ->label('Redrive')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('warning')
                ->requiresConfirmation()
                ->modalDescription('Reset attempts and enqueue the delivery again?')
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof OutboundDelivery
                        && in_array($record->status, OutboundDelivery::DLQ_STATUSES, true);
                })
                ->action(function (): void {
                    $record = $this->getRecord();

                    if (! $record instanceof OutboundDelivery) {
                        return;
                    }

                    app(RedriveDelivery::class)->handle($record, 'user', OutboundDeliveryResource::actorId());

                    Notification::make()
                        ->title('Delivery queued for redrive')
                        ->success()
                        ->send();
                }),
        ];
    }
}
