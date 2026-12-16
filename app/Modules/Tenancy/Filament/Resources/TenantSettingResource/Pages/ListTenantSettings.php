<?php

namespace App\Modules\Tenancy\Filament\Resources\TenantSettingResource\Pages;

use App\Modules\Tenancy\Filament\Resources\TenantSettingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTenantSettings extends ListRecords
{
    protected static string $resource = TenantSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
