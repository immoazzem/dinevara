<?php

namespace App\Modules\Customers\Filament\Resources\ReviewResource\Pages;

use App\Modules\Customers\Filament\Resources\ReviewResource;
use Filament\Resources\Pages\ListRecords;

class ListReviews extends ListRecords
{
    protected static string $resource = ReviewResource::class;
}
