<?php

namespace App\Modules\Floor\Filament\Resources\DiningTableResource\Pages;

use App\Modules\Floor\Filament\Resources\DiningTableResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDiningTables extends ListRecords
{
    protected static string $resource = DiningTableResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
