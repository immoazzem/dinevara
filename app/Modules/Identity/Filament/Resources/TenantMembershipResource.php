<?php

namespace App\Modules\Identity\Filament\Resources;

use App\Modules\Identity\Filament\Resources\TenantMembershipResource\Pages;
use App\Modules\Identity\Models\TenantMembership;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;

class TenantMembershipResource extends Resource
{
    protected static ?string $model = TenantMembership::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('user_id')->relationship('user', 'name')->required()->searchable(),
            Select::make('role')->options(array_combine(TenantMembership::ROLES, TenantMembership::ROLES))->required(),
            Select::make('branch_id')->label('Branch assignment')->relationship('branch', 'name')->nullable(),
            Select::make('status')->options(['active' => 'Active', 'suspended' => 'Suspended', 'invited' => 'Invited'])->default('active')->required(),
            TextInput::make('pin')
                ->label('PIN (leave blank to keep)')
                ->password()
                ->minLength(4)
                ->maxLength(8)
                ->dehydrated(fn ($state) => filled($state))
                ->dehydrateStateUsing(fn ($state) => null),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('user.name')->searchable(),
            TextColumn::make('user.email'),
            TextColumn::make('role')->badge(),
            TextColumn::make('branch.name')->placeholder('All branches'),
            TextColumn::make('status')->badge(),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTenantMemberships::route('/'),
            'create' => Pages\CreateTenantMembership::route('/create'),
            'edit' => Pages\EditTenantMembership::route('/{record}/edit'),
        ];
    }

    public static function applyPin(array $data, Model $record): void
    {
        if ($record instanceof TenantMembership && filled($data['pin'] ?? null)) {
            $record->pin_hash = Hash::make($data['pin']);
            $record->save();
        }
    }
}
