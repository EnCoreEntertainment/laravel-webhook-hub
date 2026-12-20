<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Actions\RedriveEvent;
use App\Filament\Resources\WebhookEventResource\Pages;
use App\Models\WebhookEvent;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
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
use Illuminate\Support\Carbon;
use Throwable;

class WebhookEventResource extends Resource
{
    protected static ?string $model = WebhookEvent::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static ?string $navigationLabel = 'Inbound events';

    protected static ?string $modelLabel = 'Inbound event';

    protected static ?string $pluralModelLabel = 'Inbound events';

    protected static ?string $slug = 'events';

    protected static ?string $recordTitleAttribute = 'external_id';

    public static function getNavigationBadge(): ?string
    {
        $count = WebhookEvent::query()->where('status', WebhookEvent::STATUS_FAILED)->count();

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
            Section::make('Event')
                ->columns(2)
                ->schema([
                    TextEntry::make('id')->label('ID'),
                    TextEntry::make('status')
                        ->badge()
                        ->color(static fn (string $state): string => self::statusColor($state)),
                    TextEntry::make('event_type')->label('Type'),
                    TextEntry::make('external_id')->label('External ID'),
                    TextEntry::make('source.slug')->label('Source'),
                    TextEntry::make('attempts'),
                    TextEntry::make('request_id')->label('Request ID')->placeholder('—'),
                    TextEntry::make('received_at')->dateTime(),
                    TextEntry::make('processed_at')->dateTime()->placeholder('—'),
                    TextEntry::make('last_error')->label('Last error')->placeholder('—')->columnSpanFull(),
                ]),
            Section::make('Payload')
                ->schema([
                    TextEntry::make('payload')
                        ->hiddenLabel()
                        ->state(static fn (WebhookEvent $record): string => (string) json_encode(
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
                TextColumn::make('external_id')->label('External ID')->searchable()->limit(32),
                TextColumn::make('source.slug')->label('Source')->toggleable(),
                TextColumn::make('attempts')->sortable(),
                TextColumn::make('received_at')->dateTime()->sortable(),
                TextColumn::make('last_error')->label('Last error')->limit(40)->toggleable(),
            ])
            ->defaultSort('received_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(array_combine(WebhookEvent::STATUSES, WebhookEvent::STATUSES)),
                SelectFilter::make('event_type')
                    ->label('Type')
                    ->options(static fn (): array => WebhookEvent::query()
                        ->select('event_type')
                        ->distinct()
                        ->orderBy('event_type')
                        ->pluck('event_type', 'event_type')
                        ->all()),
                Filter::make('received_at')
                    ->label('Received date')
                    ->schema([
                        DatePicker::make('from')->label('From'),
                        DatePicker::make('to')->label('To'),
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        $from = $data['from'] ?? null;
                        $to = $data['to'] ?? null;

                        if (is_string($from) && $from !== '') {
                            try {
                                $query->where('received_at', '>=', Carbon::parse($from)->startOfDay());
                            } catch (Throwable) {
                                // Ignore unparseable filter values.
                            }
                        }

                        if (is_string($to) && $to !== '') {
                            try {
                                $query->where('received_at', '<=', Carbon::parse($to)->endOfDay());
                            } catch (Throwable) {
                                // Ignore unparseable filter values.
                            }
                        }

                        return $query;
                    }),
                Filter::make('dlq')
                    ->label('DLQ only (failed)')
                    ->toggle()
                    ->query(static fn (Builder $query): Builder => $query->where('status', WebhookEvent::STATUS_FAILED)),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('redrive')
                    ->label('Redrive')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalDescription('Reset attempts and enqueue the event for processing again?')
                    ->visible(static fn (WebhookEvent $record): bool => $record->status === WebhookEvent::STATUS_FAILED)
                    ->action(static function (WebhookEvent $record): void {
                        app(RedriveEvent::class)->handle($record, 'user', self::actorId());

                        Notification::make()
                            ->title('Event queued for redrive')
                            ->success()
                            ->send();
                    }),
            ]);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListWebhookEvents::route('/'),
            'view' => Pages\ViewWebhookEvent::route('/{record}'),
        ];
    }

    public static function statusColor(string $status): string
    {
        return match ($status) {
            WebhookEvent::STATUS_PROCESSED => 'success',
            WebhookEvent::STATUS_FAILED => 'danger',
            WebhookEvent::STATUS_PROCESSING, WebhookEvent::STATUS_QUEUED => 'warning',
            WebhookEvent::STATUS_IGNORED, WebhookEvent::STATUS_DUPLICATE => 'gray',
            default => 'info',
        };
    }

    public static function actorId(): ?int
    {
        $id = auth()->id();

        return $id !== null ? (int) $id : null;
    }
}
