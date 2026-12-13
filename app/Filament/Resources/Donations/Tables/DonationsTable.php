<?php

namespace App\Filament\Resources\Donations\Tables;

use App\Models\Donation;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class DonationsTable
{
    public const STATUSES = [
        'succeeded' => 'Succeeded',
        'declined' => 'Declined',
        'unknown' => 'Check processor',
        'pending' => 'Pending',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('M j, g:i a')->timezone(fn () => filament()->getTenant()?->timezone),
                TextColumn::make('donor_name')
                    ->label('Donor')
                    ->description(fn (Donation $record): ?string => $record->donor_email ?: ($record->donor_phone ? PhoneNumber::display($record->donor_phone) : null))
                    ->placeholder('—')
                    ->searchable(['donor_name', 'donor_email', 'donor_phone']),
                TextColumn::make('amount_cents')->label('Amount')->formatStateUsing(fn (Donation $record): string => $record->amountForDisplay())->sortable(),
                TextColumn::make('source')->formatStateUsing(fn (string $state): string => Donation::SOURCES[$state] ?? $state)->badge()->color('gray'),
                TextColumn::make('status')
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'succeeded' => 'success',
                        'declined' => 'danger',
                        'unknown' => 'warning',
                        default => 'gray',
                    })
                    ->tooltip(fn (Donation $record): ?string => $record->status === 'unknown'
                        ? 'The processor gave no clear answer. Look up reference '.$record->reference.' in its dashboard before charging again.'
                        : $record->failure_message),
                TextColumn::make('card_last4')->label('Card')->formatStateUsing(fn (Donation $record): ?string => $record->cardForDisplay())->placeholder('—'),
                TextColumn::make('dedication')->placeholder('—')->limit(40)->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('charge_id')->label('Charge ID')->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->options(self::STATUSES),
                SelectFilter::make('source')->options(Donation::SOURCES),
            ])
            ->recordActions([
                // The donor's receipt on the CRM's site, the same link their thank-you text has.
                Action::make('receipt')
                    ->label('Receipt')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (Donation $record): ?string => $record->receipt_url, shouldOpenInNewTab: true)
                    ->visible(fn (Donation $record): bool => filled($record->receipt_url)),
            ]);
    }
}
