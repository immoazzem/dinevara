<?php

namespace App\Modules\Platform\Filament\Resources;

use App\Modules\Platform\Filament\Resources\TenantResource\Pages;
use App\Modules\Platform\Models\Tenant;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TenantResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(120),
            TextInput::make('slug')->required()->maxLength(80),
            Select::make('status')->options(['active' => 'Active', 'suspended' => 'Suspended'])->default('active')->required(),
            TextInput::make('default_locale')->default('bn')->maxLength(10),
            TextInput::make('timezone')->default('Asia/Dhaka')->maxLength(60),
            TextInput::make('currency')->default('BDT')->maxLength(3),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable(),
            TextColumn::make('slug'),
            TextColumn::make('status')->badge(),
            TextColumn::make('currency'),
            TextColumn::make('created_at')->dateTime(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTenants::route('/'),
            'create' => Pages\CreateTenant::route('/create'),
            'edit' => Pages\EditTenant::route('/{record}/edit'),
        ];
    }
}
