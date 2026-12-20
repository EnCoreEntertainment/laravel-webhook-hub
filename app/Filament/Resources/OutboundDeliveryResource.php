<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Actions\RedriveDelivery;
use App\Filament\Resources\OutboundDeliveryResource\Pages;
use App\Filament\Resources\OutboundDeliveryResource\RelationManagers\DeliveryAttemptsRelationManager;
use App\Models\OutboundDelivery;
use App\Models\OutboundEndpoint;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OutboundDeliveryResource extends Resource
{
    protected static ?string $model = OutboundDelivery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static ?string $navigationLabel = 'Outbound deliveries';

    protected static ?string $modelLabel = 'Outbound delivery';

    protected static ?string $pluralModelLabel = 'Outbound deliveries';

    protected static ?string $slug = 'deliveries';

    protected static ?string $recordTitleAttribute = 'webhook_id';

    public static function getNavigationBadge(): ?string
    {
        $count = OutboundDelivery::query()->whereIn('status', OutboundDelivery::DLQ_STATUSES)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Delivery')
                ->columns(2)
                ->schema([
                    TextEntry::make('id')->label('ID'),
                    TextEntry::make('status')
                        ->badge()
                        ->color(static fn (string $state): string => self::statusColor($state)),
                    TextEntry::make('event_type')->label('Type'),
                    TextEntry::make('webhook_id')->label('Webhook ID'),
                    TextEntry::make('endpoint.url')->label('Endpoint URL'),
                    TextEntry::make('attempts'),
                    TextEntry::make('last_response_code')->label('Last HTTP status')->placeholder('—'),
                    TextEntry::make('next_attempt_at')->dateTime()->placeholder('—'),
                    TextEntry::make('delivered_at')->dateTime()->placeholder('—'),
                    TextEntry::make('created_at')->dateTime(),
                    TextEntry::make('last_error')->label('Last error')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make('Payload')
                ->schema([
                    TextEntry::make('payload')
                        ->hiddenLabel()
                        ->state(static fn (OutboundDelivery $record): string => (string) json_encode(
                            $record->payload,
                            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                        ))
                        ->extraAttributes(['class' => 'font-mono text-xs whitespace-pre-wrap break-all']),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('status')
                    ->badge()
                    ->color(static fn (string $state): string => self::statusColor($state))
                    ->sortable(),
                TextColumn::make('event_type')->label('Type')->searchable()->sortable(),
                TextColumn::make('endpoint.url')->label('Endpoint')->limit(40)->toggleable(),
                TextColumn::make('attempts')->sortable(),
                TextColumn::make('last_response_code')->label('HTTP')->placeholder('—'),
                TextColumn::make('next_attempt_at')->dateTime()->placeholder('—')->toggleable(),
                TextColumn::make('delivered_at')->dateTime()->placeholder('—')->toggleable(),
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('last_error')->label('Last error')->limit(40)->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(array_combine(OutboundDelivery::STATUSES, OutboundDelivery::STATUSES)),
                SelectFilter::make('endpoint_id')
                    ->label('Endpoint')
                    ->options(static fn (): array => OutboundEndpoint::query()
                        ->orderBy('id')
                        ->pluck('url', 'id')
                        ->all()),
                Filter::make('dlq')
                    ->label('DLQ only (failed/dead)')
                    ->toggle()
                    ->query(static fn (Builder $query): Builder => $query->whereIn('status', OutboundDelivery::DLQ_STATUSES)),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('redrive')
                    ->label('Redrive')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Reset attempts and enqueue the delivery again?')
                    ->visible(static fn (OutboundDelivery $record): bool => in_array($record->status, OutboundDelivery::DLQ_STATUSES, true))
                    ->action(static function (OutboundDelivery $record): void {
                        app(RedriveDelivery::class)->handle($record, 'user', self::actorId());

                        Notification::make()
                            ->title('Delivery queued for redrive')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * @return array<int, class-string<DeliveryAttemptsRelationManager>>
     */
    public static function getRelations(): array
    {
        return [
            DeliveryAttemptsRelationManager::class,
        ];
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOutboundDeliveries::route('/'),
            'view' => Pages\ViewOutboundDelivery::route('/{record}'),
        ];
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            OutboundDelivery::STATUS_DELIVERED => 'success',
            OutboundDelivery::STATUS_FAILED, OutboundDelivery::STATUS_DEAD => 'danger',
            OutboundDelivery::STATUS_DELIVERING => 'info',
            default => 'gray',
        };
    }

    public static function actorId(): ?int
    {
        $id = auth()->id();

        return $id !== null ? (int) $id : null;
    }
}
