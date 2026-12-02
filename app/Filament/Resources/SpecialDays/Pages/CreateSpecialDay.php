<?php

namespace App\Filament\Resources\SpecialDays\Pages;

use App\Filament\Resources\SpecialDays\SpecialDayResource;
use Filament\Resources\Pages\CreateRecord;

class CreateSpecialDay extends CreateRecord
{
    protected static string $resource = SpecialDayResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return SpecialDayResource::tidy($data);
    }
}
