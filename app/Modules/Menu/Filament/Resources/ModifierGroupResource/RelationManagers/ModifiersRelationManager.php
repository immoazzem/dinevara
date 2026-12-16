<?php

namespace App\Modules\Menu\Filament\Resources\ModifierGroupResource\RelationManagers;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ModifiersRelationManager extends RelationManager
{
    protected static string $relationship = 'modifiers';

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name_en')->required()->maxLength(120),
            TextInput::make('name_bn')->required()->maxLength(120),
            TextInput::make('price_delta_minor')->label('Price delta (paisa)')->numeric()->default(0),
            Toggle::make('is_available')->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name_en'),
            TextColumn::make('name_bn'),
            TextColumn::make('price_delta_minor')->label('Delta')
                ->formatStateUsing(fn (int $state) => ($state >= 0 ? '+' : '−').'৳'.number_format(abs($state) / 100, 2)),
            IconColumn::make('is_available')->boolean(),
        ]);
    }
}
