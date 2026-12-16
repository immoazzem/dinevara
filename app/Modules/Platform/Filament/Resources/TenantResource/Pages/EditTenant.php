<?php

namespace App\Modules\Platform\Filament\Resources\TenantResource\Pages;

use App\Modules\Platform\Filament\Resources\TenantResource;
use Filament\Resources\Pages\EditRecord;

class EditTenant extends EditRecord
{
    protected static string $resource = TenantResource::class;
}
