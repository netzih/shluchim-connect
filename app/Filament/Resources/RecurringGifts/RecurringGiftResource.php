<?php

namespace App\Filament\Resources\RecurringGifts;

use App\Filament\Resources\RecurringGifts\Pages\ListRecurringGifts;
use App\Filament\Resources\RecurringGifts\Tables\RecurringGiftsTable;
use App\Models\Organization;
use App\Models\RecurringGift;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class RecurringGiftResource extends Resource
{
    protected static ?string $model = RecurringGift::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Activity';

    protected static ?string $navigationLabel = 'Monthly gifts';

    protected static ?string $modelLabel = 'monthly gift';

    protected static ?int $navigationSort = 4;

    public static function canViewAny(): bool
    {
        $organization = Filament::getTenant();

        return $organization instanceof Organization && (auth()->user()?->canManage($organization) ?? false);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return RecurringGiftsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRecurringGifts::route('/'),
        ];
    }
}
