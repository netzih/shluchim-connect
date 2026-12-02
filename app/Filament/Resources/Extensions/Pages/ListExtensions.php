<?php

namespace App\Filament\Resources\Extensions\Pages;

use App\Filament\Actions\PreviewCallAction;
use App\Filament\Resources\Extensions\ExtensionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListExtensions extends ListRecords
{
    protected static string $resource = ExtensionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            PreviewCallAction::make(),
            CreateAction::make(),
        ];
    }
}
