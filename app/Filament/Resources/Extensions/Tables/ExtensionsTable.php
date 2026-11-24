<?php

namespace App\Filament\Resources\Extensions\Tables;

use App\Support\PhoneNumber;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;

class ExtensionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('digit')
            ->columns([
                TextColumn::make('digit')->label('Key'),
                TextColumn::make('name'),
                TextColumn::make('phone')
                    ->label('Forwards to')
                    ->formatStateUsing(fn (?string $state): string => PhoneNumber::display($state)),
                ToggleColumn::make('enabled')->label('In the menu'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
