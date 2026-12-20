<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\AuditLogResource\Pages;
use App\Models\AuditLog;
use App\Models\Tenant;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $navigationLabel = 'Audit log';

    protected static ?string $modelLabel = 'Audit log entry';

    protected static ?string $pluralModelLabel = 'Audit log';

    protected static ?string $slug = 'audit-logs';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Audit entry')
                ->columns(2)
                ->schema([
                    TextEntry::make('id')->label('ID'),
                    TextEntry::make('created_at')->dateTime(),
                    TextEntry::make('tenant.name')->label('Tenant')->placeholder('—'),
                    TextEntry::make('action')->badge(),
                    TextEntry::make('actor_type')->label('Actor type')->badge(),
                    TextEntry::make('actor_id')->label('Actor ID')->placeholder('—'),
                    TextEntry::make('subject_type')->label('Subject type'),
                    TextEntry::make('subject_id')->label('Subject ID')->placeholder('—'),
                ]),
            Section::make('Meta')
                ->schema([
                    TextEntry::make('meta')
                        ->hiddenLabel()
                        ->state(static fn (AuditLog $record): string => $record->meta === null
                            ? '—'
                            : (string) json_encode($record->meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
                        ->extraAttributes(['class' => 'font-mono text-xs whitespace-pre-wrap break-all']),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('tenant.name')->label('Tenant')->placeholder('—'),
                TextColumn::make('action')->badge()->color('info')->searchable(),
                TextColumn::make('actor_type')->label('Actor')->badge()->color('gray'),
                TextColumn::make('actor_id')->label('Actor ID')->placeholder('—')->toggleable(),
                TextColumn::make('subject_type')->label('Subject')->limit(40)->toggleable(),
                TextColumn::make('subject_id')->label('Subject ID')->placeholder('—'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('action')
                    ->options(static fn (): array => AuditLog::query()
                        ->select('action')
                        ->distinct()
                        ->orderBy('action')
                        ->pluck('action', 'action')
                        ->all()),
                SelectFilter::make('tenant_id')
                    ->label('Tenant')
                    ->options(static fn (): array => Tenant::query()->orderBy('name')->pluck('name', 'id')->all()),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * @return array<string, PageRegistration>
     */
    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAuditLogs::route('/'),
            'view' => Pages\ViewAuditLog::route('/{record}'),
        ];
    }
}
