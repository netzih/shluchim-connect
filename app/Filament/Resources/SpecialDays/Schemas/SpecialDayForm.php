<?php

namespace App\Filament\Resources\SpecialDays\Schemas;

use App\Models\SpecialDay;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class SpecialDayForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->placeholder('Thanksgiving, or Chanukah')
                    ->helperText('Used in the default message, like "Our office is closed today for Thanksgiving."')
                    ->required()
                    ->maxLength(80),
                Radio::make('kind')
                    ->label('On this day')
                    ->options([
                        'closed' => 'We’re closed. Callers hear this message, then can leave a voicemail.',
                        'greeting' => 'We’re open, with a holiday greeting before the menu.',
                    ])
                    ->default('closed')
                    ->required()
                    ->live(),
                Radio::make('repeats')
                    ->label('When')
                    ->options([
                        'dates' => 'On set dates',
                        'holiday' => 'Every year on a Jewish holiday',
                    ])
                    ->default('dates')
                    ->afterStateHydrated(fn (Radio $component, ?SpecialDay $record) => $component->state($record?->holiday ? 'holiday' : 'dates'))
                    ->required()
                    ->live(),
                DatePicker::make('starts_on')
                    ->label('First day')
                    ->native(false)
                    ->displayFormat('M j, Y')
                    ->visible(fn (Get $get): bool => $get('repeats') !== 'holiday')
                    ->required(fn (Get $get): bool => $get('repeats') !== 'holiday'),
                DatePicker::make('ends_on')
                    ->label('Last day')
                    ->helperText('Leave empty for a single day.')
                    ->native(false)
                    ->displayFormat('M j, Y')
                    ->afterOrEqual('starts_on')
                    ->visible(fn (Get $get): bool => $get('repeats') !== 'holiday'),
                Select::make('holiday')
                    ->options(collect(SpecialDay::HOLIDAYS)->map(fn (array $holiday): string => $holiday['label'])->all())
                    ->helperText('Days when work is forbidden already get your Shabbos message, so this matters most for Chol Hamoed, Chanukah, Purim and fast days.')
                    ->visible(fn (Get $get): bool => $get('repeats') === 'holiday')
                    ->required(fn (Get $get): bool => $get('repeats') === 'holiday'),
                Textarea::make('message')
                    ->label('What callers hear')
                    ->rows(3)
                    ->placeholder(fn (Get $get): string => $get('kind') === 'greeting'
                        ? 'Thank you for calling the Chabad House, and happy Chanukah!'
                        : 'Thank you for calling the Chabad House. Our office is closed today for Thanksgiving.')
                    ->helperText(fn (Get $get): string => $get('kind') === 'greeting'
                        ? 'Plays instead of your usual greeting. The menu options are read after it.'
                        : 'Leave empty to use the example above, with this day’s name.')
                    ->maxLength(1000)
                    ->columnSpanFull(),
                FileUpload::make('audio')
                    ->label('Or a recording')
                    ->disk('public')
                    ->directory(fn (): string => 'audio/'.Filament::getTenant()?->uuid)
                    ->acceptedFileTypes(['audio/mpeg', 'audio/mp3', 'audio/wav', 'audio/x-wav', 'audio/wave'])
                    ->maxSize(10240)
                    ->helperText('MP3 or WAV. Plays instead of the message above.'),
                Toggle::make('enabled')
                    ->label('On')
                    ->default(true),
            ]);
    }
}
