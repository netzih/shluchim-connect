<?php

namespace App\Filament\Resources\SavedReplies\Schemas;

use App\Services\MessageSender;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class SavedReplyForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('title')
                    ->label('Name')
                    ->placeholder('Service times')
                    ->helperText('Only your team sees this, when picking a reply.')
                    ->required()
                    ->maxLength(80),
                Textarea::make('body')
                    ->label('Text')
                    ->placeholder('Shacharis is at 8:30 on Sunday and 7:00 on weekdays. We would love to see you!')
                    ->helperText('Put {first name} where the person\'s first name should go. Whoever sends it can still change the text first.')
                    ->rows(4)
                    ->required()
                    ->maxLength(MessageSender::MAX_LENGTH)
                    ->columnSpanFull(),
            ]);
    }
}
