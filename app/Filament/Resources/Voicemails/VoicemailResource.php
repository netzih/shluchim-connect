<?php

namespace App\Filament\Resources\Voicemails;

use App\Filament\Resources\Voicemails\Pages\ListVoicemails;
use App\Filament\Resources\Voicemails\Tables\VoicemailsTable;
use App\Models\Voicemail;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class VoicemailResource extends Resource
{
    protected static ?string $model = Voicemail::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Activity';

    protected static ?int $navigationSort = 1;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $unheard = static::getEloquentQuery()->whereNull('heard_at')->count();

        return $unheard ? (string) $unheard : null;
    }

    public static function table(Table $table): Table
    {
        return VoicemailsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVoicemails::route('/'),
        ];
    }
}
