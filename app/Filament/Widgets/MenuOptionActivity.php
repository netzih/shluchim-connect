<?php

namespace App\Filament\Widgets;

use App\Models\Extension;
use App\Models\Organization;
use App\Services\ActivityReport;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class MenuOptionActivity extends TableWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Calls by menu option';

    public function table(Table $table): Table
    {
        /** @var Organization $organization */
        $organization = Filament::getTenant();
        $range = ActivityReport::range($organization, $this->pageFilters['period'] ?? null);

        return $table
            ->query(fn (): Builder => Extension::query()
                ->where('organization_id', $organization->id)
                ->withCount([
                    'calls as calls_count' => fn (Builder $query) => $query->whereBetween('created_at', $range),
                    'calls as answered_count' => fn (Builder $query) => $query->whereBetween('created_at', $range)->where('accepted', true),
                ]))
            ->defaultSort('digit')
            ->paginated(false)
            ->columns([
                TextColumn::make('digit')->label('Key'),
                TextColumn::make('name'),
                TextColumn::make('calls_count')->label('Calls')->numeric(),
                TextColumn::make('answered_count')->label('Answered')->numeric(),
            ])
            ->emptyStateHeading('No menu options yet');
    }
}
