<?php

namespace App\Modules\Menu\Filament\Resources;

use App\Modules\Menu\Filament\Resources\CategoryResource\Pages;
use App\Modules\Menu\Models\Category;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name_en')->required()->maxLength(120),
            TextInput::make('name_bn')->required()->maxLength(120),
            TextInput::make('slug')->required()->maxLength(120),
            TextInput::make('sort_order')->numeric()->default(0),
            Toggle::make('is_active')->default(true),
            TimePicker::make('available_from')->nullable(),
            TimePicker::make('available_to')->nullable(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name_bn')->label('নাম')->searchable(),
            TextColumn::make('name_en')->searchable(),
            TextColumn::make('slug'),
            TextColumn::make('products_count')->counts('products')->label('Products'),
            IconColumn::make('is_active')->boolean(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCategories::route('/'),
            'create' => Pages\CreateCategory::route('/create'),
            'edit' => Pages\EditCategory::route('/{record}/edit'),
        ];
    }
}
