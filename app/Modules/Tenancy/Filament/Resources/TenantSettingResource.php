<?php

namespace App\Modules\Tenancy\Filament\Resources;

use App\Modules\Tenancy\Filament\Resources\TenantSettingResource\Pages;
use App\Modules\Tenancy\Models\TenantSetting;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TenantSettingResource extends Resource
{
    protected static ?string $model = TenantSetting::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('key')->required()->maxLength(120),
            Select::make('branch_id')
                ->label('Branch override')
                ->relationship('branch', 'name')
                ->nullable(),
            KeyValue::make('value')->label('Value (JSON object)'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('key')->searchable(),
            TextColumn::make('branch.name')->placeholder('All branches'),
            TextColumn::make('value')->formatStateUsing(fn ($state) => json_encode($state)),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTenantSettings::route('/'),
            'create' => Pages\CreateTenantSetting::route('/create'),
            'edit' => Pages\EditTenantSetting::route('/{record}/edit'),
        ];
    }
}
