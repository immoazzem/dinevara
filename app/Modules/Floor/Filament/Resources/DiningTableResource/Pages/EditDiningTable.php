<?php

namespace App\Modules\Floor\Filament\Resources\DiningTableResource\Pages;

use App\Modules\Floor\Filament\Resources\DiningTableResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDiningTable extends EditRecord
{
    protected static string $resource = DiningTableResource::class;

    protected function getHeaderActions(): array
    {
        return [DeleteAction::make()];
    }
}
