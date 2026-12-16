<?php

namespace App\Modules\Tenancy\Filament\Resources\TenantSettingResource\Pages;

use App\Modules\Tenancy\Filament\Resources\TenantSettingResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTenantSetting extends EditRecord
{
    protected static string $resource = TenantSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
