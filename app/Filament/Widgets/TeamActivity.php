<?php

namespace App\Filament\Widgets;

use App\Models\Organization;
use App\Models\User;
use App\Services\ActivityReport;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class TeamActivity extends TableWidget
{
    use InteractsWithPageFilters;

    protected static ?string $heading = 'Team';

    public function table(Table $table): Table
    {
        /** @var Organization $organization */
        $organization = Filament::getTenant();
        $range = ActivityReport::range($organization, $this->pageFilters['period'] ?? null);
        $inRange = fn (Builder $query) => $query->where('organization_id', $organization->id)->whereBetween('created_at', $range);

        return $table
            ->query(fn (): Builder => User::query()
                ->whereHas('organizations', fn (Builder $query) => $query->whereKey($organization->id))
                ->withCount([
                    'sentMessages as texts_count' => $inRange,
                    'placedCalls as calls_count' => fn (Builder $query) => $inRange($query)->where('direction', 'outbound'),
                    'conversationNotes as notes_count' => $inRange,
                ]))
            ->defaultSort('name')
            ->paginated(false)
            ->columns([
                TextColumn::make('name'),
                TextColumn::make('texts_count')->label('Texts sent')->numeric(),
                TextColumn::make('calls_count')->label('Calls made')->numeric(),
                TextColumn::make('notes_count')->label('Notes')->numeric(),
            ]);
    }
}
