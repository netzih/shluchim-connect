<?php

namespace App\Filament\Actions;

use App\Enums\LineStatus;
use App\Models\Organization;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Throwable;

/**
 * "Call me to hear it": rings a staff member's phone and plays what callers hear.
 */
class PreviewCallAction
{
    public static function make(): Action
    {
        return Action::make('previewCall')
            ->label('Call me to hear it')
            ->color('gray')
            ->icon('heroicon-o-speaker-wave')
            ->visible(fn (): bool => filled(self::organization()?->phone_number) && (bool) self::organization()?->hasTelephony())
            ->schema([
                Select::make('as')
                    ->label('What to hear')
                    ->options([
                        'now' => 'What callers hear right now',
                        LineStatus::Open->value => 'The menu (office hours)',
                        LineStatus::AfterHours->value => 'The after-hours message',
                        LineStatus::Shabbos->value => 'The Shabbos message',
                    ])
                    ->default('now')
                    ->required(),
                TextInput::make('phone')
                    ->label('Call me at')
                    ->tel()
                    ->default(fn (): string => PhoneNumber::display(auth()->user()?->phone ?: self::organization()?->extensions()->where('enabled', true)->value('phone')))
                    ->required(),
            ])
            ->modalDescription('We call you from your organization\'s number and play it. Nothing is logged and no keys work during the preview.')
            ->modalSubmitActionLabel('Call me')
            ->action(function (array $data): void {
                $organization = self::organization();
                $to = PhoneNumber::toE164($data['phone']);

                if (! $to) {
                    Notification::make()->danger()->title('Enter a valid phone number.')->send();

                    return;
                }

                $state = $data['as'] === 'now' ? '' : $data['as'];

                try {
                    $organization->telephony()->callToPreview($to, $state);
                    Notification::make()->success()->title('Calling you now…')->send();
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title($organization->telephony()->name().' could not place the call.')->body($exception->getMessage())->send();
                }
            });
    }

    private static function organization(): ?Organization
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Organization ? $tenant : null;
    }
}
