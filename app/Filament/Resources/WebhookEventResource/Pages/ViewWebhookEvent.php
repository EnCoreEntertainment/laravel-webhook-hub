<?php

declare(strict_types=1);

namespace App\Filament\Resources\WebhookEventResource\Pages;

use App\Actions\RedriveEvent;
use App\Filament\Resources\WebhookEventResource;
use App\Models\WebhookEvent;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

class ViewWebhookEvent extends ViewRecord
{
    protected static string $resource = WebhookEventResource::class;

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
                ->modalDescription('Reset attempts and enqueue the event for processing again?')
                ->visible(function (): bool {
                    $record = $this->getRecord();

                    return $record instanceof WebhookEvent && $record->status === WebhookEvent::STATUS_FAILED;
                })
                ->action(function (): void {
                    $record = $this->getRecord();

                    if (! $record instanceof WebhookEvent) {
                        return;
                    }

                    app(RedriveEvent::class)->handle($record, 'user', WebhookEventResource::actorId());

                    Notification::make()
                        ->title('Event queued for redrive')
                        ->success()
                        ->send();
                }),
        ];
    }
}
