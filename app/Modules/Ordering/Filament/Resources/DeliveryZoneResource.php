<?php

namespace App\Modules\Ordering\Filament\Resources;

use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Tenancy\TenantContext;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DeliveryZoneResource extends Resource
{
    protected static ?string $model = DeliveryZone::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'Delivery zones';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('branch_id')->relationship('branch', 'name')->required(),
            TextInput::make('name_en')->label('Area (English)')->required()->maxLength(120),
            TextInput::make('name_bn')->label('Area (Bengali)')->maxLength(120),
            TextInput::make('fee_minor')->label('Delivery fee (paisa)')->numeric()->required()->default(0),
            TextInput::make('min_order_minor')->label('Minimum order (paisa)')->numeric()->required()->default(0),
            TextInput::make('sort_order')->numeric()->default(0),
            Toggle::make('is_active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('branch.name')->label('Branch'),
            TextColumn::make('name_en')->label('Area')->searchable(),
            TextColumn::make('fee_minor')->label('Fee')->formatStateUsing(fn ($state) => '৳'.number_format($state / 100, 2)),
            TextColumn::make('min_order_minor')->label('Minimum')->formatStateUsing(fn ($state) => '৳'.number_format($state / 100, 2)),
            IconColumn::make('is_active')->boolean(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDeliveryZones::route('/'),
            'create' => Pages\CreateDeliveryZone::route('/create'),
            'edit' => Pages\EditDeliveryZone::route('/{record}/edit'),
        ];
    }

    /** Branch-assigned staff see only their branch's zones. */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $membership = app(TenantContext::class)->membership();
        if ($membership !== null && $membership->branch_id !== null) {
            $query->where('branch_id', $membership->branch_id);
        }

        return $query;
    }
}
