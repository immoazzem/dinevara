<?php

namespace App\Modules\Customers\Filament\Resources;

use App\Modules\Customers\Filament\Resources\ReviewResource\Pages;
use App\Modules\Customers\Models\Review;
use App\Modules\Tenancy\TenantContext;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewResource extends Resource
{
    protected static ?string $model = Review::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-star';

    protected static ?string $navigationLabel = 'Reviews';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('rating')->numeric()->disabled(),
            Textarea::make('body')->disabled(),
            Toggle::make('is_visible')->label('Visible on the public site'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('created_at')->dateTime()->label('When'),
            TextColumn::make('customer.name')->label('Customer'),
            TextColumn::make('rating')->label('Stars'),
            TextColumn::make('body')->limit(60),
            IconColumn::make('is_visible')->boolean()->label('Visible'),
        ])->defaultSort('created_at', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReviews::route('/'),
            'edit' => Pages\EditReview::route('/{record}/edit'),
        ];
    }

    /** Branch-assigned staff moderate only their branch's reviews. */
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
