<?php

namespace App\Modules\Menu\Filament\Resources;

use App\Modules\Menu\Filament\Resources\ProductResource\Pages;
use App\Modules\Menu\Filament\Resources\ProductResource\RelationManagers\BranchProductsRelationManager;
use App\Modules\Menu\Models\Product;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-book-open';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('category_id')->relationship('category', 'name_en')->required(),
            TextInput::make('name_en')->required()->maxLength(160),
            TextInput::make('name_bn')->required()->maxLength(160),
            Textarea::make('description_en')->rows(2),
            Textarea::make('description_bn')->rows(2),
            TextInput::make('price_minor')->label('Price (paisa)')->numeric()->required()->helperText('100 paisa = ৳1'),
            TextInput::make('cost_price_minor')->label('Cost (paisa)')->numeric()->nullable(),
            TextInput::make('prep_minutes')->numeric()->default(10),
            Select::make('station')->options(['kitchen' => 'Kitchen', 'grill' => 'Grill', 'bar' => 'Drinks bar'])->default('kitchen'),
            TextInput::make('spice_level')->numeric()->minValue(0)->maxValue(5)->default(0),
            Select::make('dietary_tags')->label('Dietary tags')->multiple()->options([
                'vegetarian' => 'Vegetarian',
                'vegan' => 'Vegan',
                'halal' => 'Halal',
                'gluten-free' => 'Gluten-free',
                'nut-free' => 'Nut-free',
                'dairy-free' => 'Dairy-free',
            ])->helperText('Shown on the public menu and QR menu; used by the dietary filter.'),
            Select::make('allergens')->label('Allergens present')->multiple()->options([
                'egg' => 'Egg',
                'milk' => 'Milk',
                'gluten' => 'Gluten',
                'nuts' => 'Tree nuts',
                'peanut' => 'Peanut',
                'soy' => 'Soy',
                'fish' => 'Fish',
                'shellfish' => 'Shellfish',
                'sesame' => 'Sesame',
            ])->helperText('List every allergen this dish contains. Only meaningful when verification below is on.'),
            Toggle::make('allergens_verified')->label('Allergen information verified')
                ->helperText('Turn on only after checking the recipe. When off, the public menu says "অ্যালার্জেন নিশ্চিত নয় — কর্মীদের জিজ্ঞাসা করুন" and allergen filters hide this dish.'),
            Toggle::make('is_available')->label('Available (uncheck = 86)')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name_bn')->label('নাম')->searchable(),
            TextColumn::make('name_en')->searchable(),
            TextColumn::make('category.name_en')->label('Category'),
            TextColumn::make('price_minor')->label('Price')->formatStateUsing(fn (int $state) => '৳'.number_format($state / 100, 2)),
            TextColumn::make('station'),
            TextColumn::make('dietary_tags')->label('Dietary')->badge(),
            TextColumn::make('allergens')->label('Allergens')->badge(),
            IconColumn::make('allergens_verified')->boolean()->label('Allergens verified'),
            IconColumn::make('is_available')->boolean()->label('Available'),
        ]);
    }

    public static function getRelations(): array
    {
        return [BranchProductsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}
