<?php

namespace App\Filament\Resources\SpecialDays\Tables;

use App\Models\SpecialDay;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

class SpecialDaysTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('starts_on')
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('kind')
                    ->label('Callers hear')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => $state === 'closed' ? 'Closed message' : 'Holiday greeting')
                    ->color(fn (string $state): string => $state === 'closed' ? 'gray' : 'warning'),
                TextColumn::make('when')
                    ->label('When')
                    ->state(fn (SpecialDay $record): string => self::when($record)),
                TextColumn::make('next')
                    ->label('Next')
                    ->state(function (SpecialDay $record): string {
                        $tenant = Filament::getTenant();
                        $next = $record->nextOccurrence(now($tenant?->timezone), (bool) $tenant?->in_israel);

                        return $next ? ($next->isToday() ? 'Today' : $next->format('D, M j, Y')) : 'Past';
                    }),
                ToggleColumn::make('enabled')->label('On'),
            ])
            ->emptyStateHeading('No special days yet')
            ->emptyStateDescription('Add days the office is closed, like Thanksgiving, or a greeting for a holiday like Chanukah.')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    private static function when(SpecialDay $day): string
    {
        if ($day->holiday) {
            return 'Every year: '.(SpecialDay::HOLIDAYS[$day->holiday]['label'] ?? $day->holiday);
        }

        if (! $day->starts_on) {
            return '—';
        }

        return $day->ends_on && ! $day->ends_on->isSameDay($day->starts_on)
            ? $day->starts_on->format('M j').' to '.$day->ends_on->format('M j, Y')
            : $day->starts_on->format('M j, Y');
    }
}
