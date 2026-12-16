<?php

namespace App\Modules\Identity\Filament\Resources\TenantMembershipResource\Pages;

use App\Modules\Identity\Filament\Resources\TenantMembershipResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTenantMemberships extends ListRecords
{
    protected static string $resource = TenantMembershipResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
