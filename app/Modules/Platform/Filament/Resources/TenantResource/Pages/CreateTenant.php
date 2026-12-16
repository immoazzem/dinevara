<?php

namespace App\Modules\Platform\Filament\Resources\TenantResource\Pages;

use App\Modules\Platform\Filament\Resources\TenantResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;
}
