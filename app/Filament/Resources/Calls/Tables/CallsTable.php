<?php

namespace App\Filament\Resources\Calls\Tables;

use App\Support\PhoneNumber;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class CallsTable
{
    public const OUTCOMES = [
        'answered' => 'Answered',
        'voicemail' => 'Voicemail',
        'after_hours' => 'After hours',
        'emergency' => 'Emergency, not answered',
        'shabbos' => 'Shabbos / Yom Tov',
        'closed' => 'Closed day',
        'donation' => 'Donated by phone',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('M j, g:i a')->timezone(fn () => filament()->getTenant()?->timezone),
                TextColumn::make('from')->label('Caller')->formatStateUsing(fn (?string $state): string => PhoneNumber::display($state))->searchable(),
                TextColumn::make('extension.name')->label('Pressed')->placeholder('—'),
                TextColumn::make('outcome')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::OUTCOMES[$state] ?? 'Hung up')
                    ->color(fn (?string $state): string => match ($state) {
                        'answered' => 'success',
                        'voicemail' => 'warning',
                        'shabbos' => 'info',
                        'emergency' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('duration')->label('Length')->formatStateUsing(fn (?int $state): string => $state ? gmdate($state >= 3600 ? 'G:i:s' : 'i:s', $state) : '—'),
            ])
            ->filters([
                SelectFilter::make('outcome')->options(self::OUTCOMES),
            ]);
    }
}
