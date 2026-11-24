<?php

namespace App\Filament\Resources\Voicemails\Tables;

use App\Models\Voicemail;
use App\Support\PhoneNumber;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

class VoicemailsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->recordClasses(fn (Voicemail $record): ?string => $record->heard_at ? null : 'font-semibold')
            ->columns([
                TextColumn::make('created_at')->label('When')->dateTime('M j, g:i a')->timezone(fn () => filament()->getTenant()?->timezone),
                TextColumn::make('from')->label('From')->formatStateUsing(fn (?string $state): string => PhoneNumber::display($state))->searchable(),
                TextColumn::make('mailbox')
                    ->label('Mailbox')
                    ->state(fn (Voicemail $record): string => $record->mailboxName() ?? 'General')
                    ->badge()
                    ->color(fn (Voicemail $record): string => $record->emergency ? 'danger' : 'gray'),
                TextColumn::make('transcript')->placeholder('—')->wrap()->limit(200)->searchable(),
                TextColumn::make('duration')->label('Length')->formatStateUsing(fn (?int $state): string => $state ? gmdate('i:s', $state) : '—'),
                TextColumn::make('recording')
                    ->label('Listen')
                    ->state(fn (Voicemail $record): HtmlString => new HtmlString(
                        '<audio controls preload="none" style="height:32px" src="'.e(route('voicemails.audio', $record)).'"></audio>'
                    )),
            ])
            ->filters([
                TernaryFilter::make('heard_at')->label('Heard')->nullable(),
            ])
            ->recordActions([
                Action::make('markHeard')
                    ->label(fn (Voicemail $record): string => $record->heard_at ? 'Mark unheard' : 'Mark heard')
                    ->icon('heroicon-o-check')
                    ->action(fn (Voicemail $record) => $record->update(['heard_at' => $record->heard_at ? null : now()])),
                DeleteAction::make(),
            ]);
    }
}
