<?php

namespace App\Modules\Identity\Filament\Resources\TenantMembershipResource\Pages;

use App\Modules\Identity\Filament\Resources\TenantMembershipResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTenantMembership extends CreateRecord
{
    protected static string $resource = TenantMembershipResource::class;

    protected function afterCreate(): void
    {
        TenantMembershipResource::applyPin($this->data, $this->record);
    }
}
