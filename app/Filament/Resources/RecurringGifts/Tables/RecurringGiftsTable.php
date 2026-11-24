<?php

namespace App\Filament\Resources\RecurringGifts\Tables;

use App\Models\RecurringGift;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class RecurringGiftsTable
{
    public const STATUSES = [
        'active' => 'Active',
        'paused' => 'Paused (card declined)',
        'cancelled' => 'Cancelled',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with('savedCard')->withSum(['donations as given_cents' => fn ($donations) => $donations->where('status', 'succeeded')], 'amount_cents'))
            ->columns([
                TextColumn::make('donor_name')->label('Donor')->description(fn (RecurringGift $record): ?string => $record->donor_email)->searchable(['donor_name', 'donor_email']),
                TextColumn::make('amount_cents')->label('Monthly')->formatStateUsing(fn (RecurringGift $record): string => $record->amountForDisplay())->sortable(),
                TextColumn::make('status')
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'active' => 'success',
                        'paused' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('next_charge_on')->label('Next gift')->date('M j, Y')->placeholder('—')->sortable(),
                TextColumn::make('card')->state(fn (RecurringGift $record): ?string => $record->savedCard?->label())->placeholder('—'),
                TextColumn::make('given_cents')->label('Given so far')->formatStateUsing(fn (?int $state): string => '$'.number_format(($state ?? 0) / 100, 2)),
                TextColumn::make('created_at')->label('Started')->date('M j, Y')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::STATUSES),
            ])
            ->recordActions([
                Action::make('cancel')
                    ->label('Cancel')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('No more monthly gifts will be charged. Gifts already given are not affected.')
                    ->visible(fn (RecurringGift $record): bool => $record->status !== 'cancelled')
                    ->action(fn (RecurringGift $record) => $record->update(['status' => 'cancelled', 'cancelled_at' => now()])),
            ]);
    }
}
