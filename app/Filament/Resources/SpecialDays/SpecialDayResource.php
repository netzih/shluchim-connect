<?php

namespace App\Filament\Resources\SpecialDays;

use App\Filament\Resources\SpecialDays\Pages\CreateSpecialDay;
use App\Filament\Resources\SpecialDays\Pages\EditSpecialDay;
use App\Filament\Resources\SpecialDays\Pages\ListSpecialDays;
use App\Filament\Resources\SpecialDays\Schemas\SpecialDayForm;
use App\Filament\Resources\SpecialDays\Tables\SpecialDaysTable;
use App\Models\SpecialDay;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class SpecialDayResource extends Resource
{
    protected static ?string $model = SpecialDay::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Set up';

    protected static ?string $modelLabel = 'special day';

    protected static ?string $navigationLabel = 'Special days';

    protected static ?int $navigationSort = 6;

    public static function form(Schema $schema): Schema
    {
        return SpecialDayForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SpecialDaysTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSpecialDays::route('/'),
            'create' => CreateSpecialDay::route('/create'),
            'edit' => EditSpecialDay::route('/{record}/edit'),
        ];
    }

    /**
     * Keeps only the fields for the chosen schedule: fixed dates or a yearly holiday.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function tidy(array $data): array
    {
        if (($data['repeats'] ?? 'dates') === 'holiday') {
            $data['starts_on'] = null;
            $data['ends_on'] = null;
        } else {
            $data['holiday'] = null;
        }

        unset($data['repeats']);

        return $data;
    }
}
