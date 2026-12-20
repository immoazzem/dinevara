<?php

namespace App\Modules\Customers\Filament\Resources\ReviewResource\Pages;

use App\Modules\Customers\Filament\Resources\ReviewResource;
use Filament\Resources\Pages\EditRecord;

class EditReview extends EditRecord
{
    protected static string $resource = ReviewResource::class;
}
