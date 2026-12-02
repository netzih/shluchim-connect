<?php

namespace App\Filament\Resources\SpecialDays\Pages;

use App\Filament\Resources\SpecialDays\SpecialDayResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSpecialDay extends EditRecord
{
    protected static string $resource = SpecialDayResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return SpecialDayResource::tidy($data);
    }
}
