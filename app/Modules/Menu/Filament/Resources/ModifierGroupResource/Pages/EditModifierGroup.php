<?php

namespace App\Modules\Menu\Filament\Resources\ModifierGroupResource\Pages;

use App\Modules\Menu\Filament\Resources\ModifierGroupResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditModifierGroup extends EditRecord
{
    protected static string $resource = ModifierGroupResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
