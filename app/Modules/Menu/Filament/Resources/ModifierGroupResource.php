<?php

namespace App\Modules\Menu\Filament\Resources;

use App\Modules\Menu\Filament\Resources\ModifierGroupResource\Pages;
use App\Modules\Menu\Filament\Resources\ModifierGroupResource\RelationManagers\ModifiersRelationManager;
use App\Modules\Menu\Models\ModifierGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ModifierGroupResource extends Resource
{
    protected static ?string $model = ModifierGroup::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name_en')->required()->maxLength(120),
            TextInput::make('name_bn')->required()->maxLength(120),
            Select::make('product_id')->relationship('product', 'name_en')->nullable()->label('Product (or leave empty for category)'),
            Select::make('category_id')->relationship('category', 'name_en')->nullable(),
            TextInput::make('min_select')->numeric()->default(0),
            TextInput::make('max_select')->numeric()->default(1),
            Toggle::make('is_required')->default(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name_en')->searchable(),
            TextColumn::make('name_bn'),
            TextColumn::make('product.name_en')->label('Product'),
            TextColumn::make('category.name_en')->label('Category'),
            TextColumn::make('modifiers_count')->counts('modifiers')->label('Options'),
            IconColumn::make('is_required')->boolean(),
        ]);
    }

    public static function getRelations(): array
    {
        return [ModifiersRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListModifierGroups::route('/'),
            'create' => Pages\CreateModifierGroup::route('/create'),
            'edit' => Pages\EditModifierGroup::route('/{record}/edit'),
        ];
    }
}
