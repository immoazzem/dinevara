<?php

namespace App\Modules\Tenancy\Filament\Resources\TenantSettingResource\Pages;

use App\Modules\Tenancy\Filament\Resources\TenantSettingResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTenantSetting extends CreateRecord
{
    protected static string $resource = TenantSettingResource::class;
}
