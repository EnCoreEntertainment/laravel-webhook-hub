<?php

declare(strict_types=1);

namespace App\Filament\Resources\OutboundDeliveryResource\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DeliveryAttemptsRelationManager extends RelationManager
{
    protected static string $relationship = 'attemptHistory';

    protected static ?string $title = 'Attempt history';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('attempt')->sortable(),
                TextColumn::make('status_code')->label('HTTP status')->placeholder('—'),
                TextColumn::make('response_ms')->label('Response time')->suffix(' ms')->placeholder('—'),
                TextColumn::make('error')->limit(80)->placeholder('—'),
                TextColumn::make('started_at')->dateTime(),
                TextColumn::make('finished_at')->dateTime()->placeholder('—'),
            ])
            ->defaultSort('attempt', 'asc')
            ->paginated(false);
    }
}
