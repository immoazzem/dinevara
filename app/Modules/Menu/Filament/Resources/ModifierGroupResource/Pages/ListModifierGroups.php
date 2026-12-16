<?php

namespace App\Modules\Menu\Filament\Resources\ModifierGroupResource\Pages;

use App\Modules\Menu\Filament\Resources\ModifierGroupResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListModifierGroups extends ListRecords
{
    protected static string $resource = ModifierGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
