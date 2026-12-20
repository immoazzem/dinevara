<?php

namespace App\Modules\Ordering\Filament\Resources;

use App\Modules\Floor\Models\Branch;
use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Tenancy\TenantContext;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

class DeliveryZoneResource extends Resource
{
    protected static ?string $model = DeliveryZone::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'Delivery zones';

    /**
     * Branch IDs the current membership may assign zones to:
     * every branch of the tenant for unassigned (owner/manager)
     * memberships, only their own branch for branch-assigned
     * ones. Enforced in the form options, in server-side
     * validation rules, and again in the create/edit pages.
     *
     * @return array<int, int>
     */
    public static function permittedBranchIds(): array
    {
        $membership = app(TenantContext::class)->membership();
        if ($membership === null) {
            return [];
        }
        if ($membership->branch_id !== null) {
            return [(int) $membership->branch_id];
        }

        return Branch::query()->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public static function assertBranchPermitted(int $branchId): void
    {
        if (! in_array($branchId, self::permittedBranchIds(), true)) {
            throw ValidationException::withMessages([
                'branch_id' => 'You cannot assign a delivery zone to that branch.',
            ]);
        }
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('branch_id')
                ->relationship('branch', 'name', fn (Builder $query) => $query->whereIn('id', self::permittedBranchIds()))
                ->rules([fn () => function (string $attribute, mixed $value, Closure $fail) {
                    if (! in_array((int) $value, self::permittedBranchIds(), true)) {
                        $fail('You cannot assign a delivery zone to that branch.');
                    }
                }])
                ->required(),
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
