<?php

namespace App\Modules\Floor\Filament\Resources;

use App\Modules\Floor\Filament\Resources\TableSessionResource\Pages;
use App\Modules\Floor\Models\TableSession;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TableSessionResource extends Resource
{
    protected static ?string $model = TableSession::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Table sessions';

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('table.name')->label('Table'),
            TextColumn::make('branch.name'),
            TextColumn::make('status')->badge(),
            TextColumn::make('guest_count')->label('Guests'),
            TextColumn::make('business_date')->date(),
            TextColumn::make('opened_at')->dateTime(),
            TextColumn::make('source'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTableSessions::route('/'),
        ];
    }
}
