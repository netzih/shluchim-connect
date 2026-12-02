<?php

namespace App\Filament\Resources\Extensions\Tables;

use App\Models\Extension;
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
                    ->label('Rings')
                    ->formatStateUsing(fn (?string $state, Extension $record): string => PhoneNumber::display($state)
                        .(count($record->also_ring ?? []) ? ' and '.count($record->also_ring).' more' : '')),
                ToggleColumn::make('enabled')->label('In the menu'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
