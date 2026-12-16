<?php

namespace App\Modules\Menu\Filament\Resources\ProductResource\RelationManagers;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BranchProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'branchProducts';

    protected static ?string $title = 'Branch pricing & availability';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('branch_id')->relationship('branch', 'name')->required(),
            TextInput::make('price_override_minor')->label('Price override (paisa)')->numeric()->nullable()
                ->helperText('Leave empty to use the base price.'),
            Toggle::make('is_available')->label('Available at this branch')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('branch.name'),
            TextColumn::make('price_override_minor')->label('Override')
                ->formatStateUsing(fn (?int $state) => $state === null ? 'Base price' : '৳'.number_format($state / 100, 2)),
            IconColumn::make('is_available')->boolean(),
        ]);
    }
}
