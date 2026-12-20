<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Exceptions\SsrfBlockedException;
use App\Filament\Resources\OutboundEndpointResource\Pages;
use App\Models\OutboundEndpoint;
use App\Services\AuditLogger;
use App\Services\SsrfGuard;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class OutboundEndpointResource extends Resource
{
    protected static ?string $model = OutboundEndpoint::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLink;

    protected static ?string $navigationLabel = 'Endpoints';

    protected static ?string $modelLabel = 'Outbound endpoint';

    protected static ?string $pluralModelLabel = 'Outbound endpoints';

    protected static ?string $slug = 'endpoints';

    protected static ?string $recordTitleAttribute = 'url';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Subscription')
                ->columns(2)
                ->schema([
                    Select::make('tenant_id')
                        ->label('Tenant')
                        ->relationship('tenant', 'name')
                        ->searchable()
                        ->preload()
                        ->required(),
                    TextInput::make('url')
                        ->label('Endpoint URL')
                        ->placeholder('https://example.com/webhooks')
                        ->required()
                        ->maxLength(2048)
                        ->rule('url')
                        ->rule(static function (): Closure {
                            return static function (string $attribute, mixed $value, Closure $fail): void {
                                if (! is_string($value) || trim($value) === '') {
                                    return;
                                }

                                try {
                                    app(SsrfGuard::class)->assertAllowed($value);
                                } catch (SsrfBlockedException $exception) {
                                    $fail($exception->getMessage());
                                }
                            };
                        })
                        ->columnSpanFull(),
                    Select::make('events')
                        ->label('Subscribed events')
                        ->multiple()
                        ->options([
                            'order.paid' => 'order.paid',
                        ])
                        ->required()
                        ->columnSpanFull(),
                    Toggle::make('active')
                        ->label('Active')
                        ->default(true)
                        ->inline(false),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('tenant.name')->label('Tenant')->sortable(),
                TextColumn::make('url')->label('URL')->limit(55)->searchable(),
                TextColumn::make('events')
                    ->state(static fn (OutboundEndpoint $record): string => implode(', ', $record->events ?? []))
                    ->badge()
                    ->color('info'),
                IconColumn::make('active')->boolean(),
                TextColumn::make('consecutive_failures')->label('Failures')->sortable(),
                TextColumn::make('circuit_open_until')->dateTime()->placeholder('—'),
                TextColumn::make('created_at')->dateTime()->sortable()->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('active')
                    ->options([
                        '1' => 'Active',
                        '0' => 'Inactive',
                    ])
                    ->query(static function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;

                        if ($value === null || $value === '') {
                            return $query;
                        }

                        return $query->where('active', (string) $value === '1');
                    }),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->using(static fn (OutboundEndpoint $record): bool => self::deleteEndpoint($record)),
            ]);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOutboundEndpoints::route('/'),
            'create' => Pages\CreateOutboundEndpoint::route('/create'),
            'edit' => Pages\EditOutboundEndpoint::route('/{record}/edit'),
        ];
    }

    public static function deleteEndpoint(OutboundEndpoint $endpoint): bool
    {
        app(AuditLogger::class)->log(
            'endpoint.deleted',
            OutboundEndpoint::class,
            $endpoint->id,
            $endpoint->tenant_id,
            'user',
            self::actorId(),
            ['url' => $endpoint->url, 'events' => $endpoint->events],
        );

        return (bool) $endpoint->delete();
    }

    public static function actorId(): ?int
    {
        $id = auth()->id();

        return $id !== null ? (int) $id : null;
    }
}
