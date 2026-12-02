<?php

namespace App\Filament\Resources\Extensions\Schemas;

use App\Models\Extension;
use App\Support\PhoneNumber;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class ExtensionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('digit')
                    ->label('Menu key')
                    ->options(fn (): array => collect(range(0, 9))
                        ->reject(fn (int $digit): bool => in_array($digit, [Filament::getTenant()?->voicemail_digit, Filament::getTenant()?->donate_digit], true))
                        ->mapWithKeys(fn (int $digit): array => [$digit => (string) $digit])
                        ->all())
                    ->helperText(fn (): string => 'Callers press this key to reach this person. Key '.Filament::getTenant()?->voicemail_digit.' is voicemail; change that in Settings.')
                    ->required()
                    ->notIn(fn (): array => array_filter([Filament::getTenant()?->voicemail_digit, Filament::getTenant()?->donate_digit], fn (?int $digit): bool => $digit !== null))
                    ->unique(
                        ignoreRecord: true,
                        modifyRuleUsing: fn (Unique $rule) => $rule->where('organization_id', Filament::getTenant()?->getKey()),
                    ),
                TextInput::make('name')
                    ->label('Name callers hear')
                    ->placeholder('Rabbi Mendel')
                    ->helperText('Read aloud as "To reach Rabbi Mendel, press 1."')
                    ->required()
                    ->maxLength(80),
                TextInput::make('phone')
                    ->label('Forward to')
                    ->tel()
                    ->placeholder('510-555-1234')
                    ->helperText('Never shown or read to callers.')
                    ->required()
                    ->formatStateUsing(fn (?string $state): string => PhoneNumber::display($state))
                    ->dehydrateStateUsing(fn (?string $state): ?string => PhoneNumber::toE164($state))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (PhoneNumber::toE164((string) $value) === null) {
                            $fail('Enter a valid phone number.');
                        }
                    }),
                Repeater::make('also_ring')
                    ->label('Also ring')
                    ->helperText('Make this a ring group: these phones ring at the same time, and whoever presses 1 first gets the call.')
                    ->simple(
                        TextInput::make('phone')
                            ->tel()
                            ->placeholder('510-555-5678')
                            ->required()
                            ->formatStateUsing(fn (?string $state): string => PhoneNumber::display($state))
                            ->dehydrateStateUsing(fn (?string $state): ?string => PhoneNumber::toE164($state))
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (PhoneNumber::toE164((string) $value) === null) {
                                    $fail('Enter a valid phone number.');
                                }
                            }),
                    )
                    ->addActionLabel('Add a phone')
                    ->maxItems(Extension::MAX_PHONES - 1)
                    ->defaultItems(0)
                    ->reorderable(false),
                Toggle::make('enabled')
                    ->label('In the menu')
                    ->default(true),
            ]);
    }
}
