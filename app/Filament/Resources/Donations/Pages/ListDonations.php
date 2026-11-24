<?php

namespace App\Filament\Resources\Donations\Pages;

use App\Filament\Pages\DonationSettings;
use App\Filament\Resources\Donations\DonationResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListDonations extends ListRecords
{
    protected static string $resource = DonationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('settings')->label('Donation settings')->icon('heroicon-o-cog-6-tooth')->url(DonationSettings::getUrl()),
        ];
    }
}
