<?php

namespace App\Modules\Identity\Filament\Resources\TenantMembershipResource\Pages;

use App\Modules\Identity\Filament\Resources\TenantMembershipResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTenantMembership extends EditRecord
{
    protected static string $resource = TenantMembershipResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }

    protected function afterSave(): void
    {
        TenantMembershipResource::applyPin($this->data, $this->record);
    }
}
