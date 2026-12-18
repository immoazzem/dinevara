<?php

namespace App\Modules\Floor\Filament\Resources;

use App\Modules\Floor\Filament\Resources\DiningTableResource\Pages;
use App\Modules\Floor\Models\DiningTable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DiningTableResource extends Resource
{
    protected static ?string $model = DiningTable::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?string $navigationLabel = 'Tables';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('branch_id')->relationship('branch', 'name')->required(),
            TextInput::make('name')->required()->maxLength(40)->helperText('e.g. T1'),
            TextInput::make('zone')->maxLength(60)->nullable(),
            TextInput::make('seats')->numeric()->default(4),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable(),
            TextColumn::make('branch.name'),
            TextColumn::make('zone'),
            TextColumn::make('seats'),
            TextColumn::make('status_cache')->label('Status'),
        ])->recordActions([
            Action::make('generateQr')
                ->label('Generate QR link')
                ->action(function (DiningTable $record) {
                    $token = $record->generateQrToken();
                    $url = route('qr.menu', [
                        'tenant' => $record->branch->tenant->slug,
                        'table' => $record->id,
                        'k' => $token,
                    ]);
                    Notification::make()
                        ->title('QR link generated (shown once)')
                        ->body($url)
                        ->persistent()
                        ->send();
                }),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDiningTables::route('/'),
            'create' => Pages\CreateDiningTable::route('/create'),
            'edit' => Pages\EditDiningTable::route('/{record}/edit'),
        ];
    }
}
