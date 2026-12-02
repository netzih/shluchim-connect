<?php

namespace App\Filament\Resources\SavedReplies\Tables;

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SavedRepliesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('title')
            ->columns([
                TextColumn::make('title')->label('Name')->searchable(),
                TextColumn::make('body')->label('Text')->limit(80)->wrap(),
            ])
            ->emptyStateHeading('No saved replies yet')
            ->emptyStateDescription('Save texts your team sends often, like service times or directions, and pick them from the reply box.')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
