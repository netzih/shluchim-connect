<?php

namespace App\Filament\Resources\Voicemails\Pages;

use App\Filament\Resources\Voicemails\VoicemailResource;
use Filament\Resources\Pages\ListRecords;

class ListVoicemails extends ListRecords
{
    protected static string $resource = VoicemailResource::class;
}
