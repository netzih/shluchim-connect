<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\ActivityStats;
use App\Filament\Widgets\MenuOptionActivity;
use App\Filament\Widgets\TeamActivity;
use App\Services\ActivityReport;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * The admin's home page: what happened on the line over a chosen period.
 */
class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Activity';

    protected static ?string $title = 'Activity';

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('period')
                ->label('Show')
                ->options(ActivityReport::PERIODS)
                ->default('this_week')
                ->selectablePlaceholder(false),
        ]);
    }

    public function getWidgets(): array
    {
        return [
            ActivityStats::class,
            MenuOptionActivity::class,
            TeamActivity::class,
        ];
    }

    public function getColumns(): int|array
    {
        return 2;
    }
}
