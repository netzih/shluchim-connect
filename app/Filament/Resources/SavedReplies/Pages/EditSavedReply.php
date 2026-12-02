<?php

namespace App\Filament\Resources\SavedReplies\Pages;

use App\Filament\Resources\SavedReplies\SavedReplyResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditSavedReply extends EditRecord
{
    protected static string $resource = SavedReplyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
