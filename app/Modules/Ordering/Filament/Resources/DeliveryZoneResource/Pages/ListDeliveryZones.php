<?php

namespace App\Modules\Ordering\Filament\Resources\DeliveryZoneResource\Pages;

use App\Modules\Ordering\Filament\Resources\DeliveryZoneResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDeliveryZones extends ListRecords
{
    protected static string $resource = DeliveryZoneResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
