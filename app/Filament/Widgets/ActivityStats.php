<?php

namespace App\Filament\Widgets;

use App\Models\Donation;
use App\Models\Organization;
use App\Services\ActivityReport;
use Filament\Facades\Filament;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ActivityStats extends StatsOverviewWidget
{
    use InteractsWithPageFilters;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected function getColumns(): int
    {
        return 3;
    }

    protected function getStats(): array
    {
        /** @var Organization $organization */
        $organization = Filament::getTenant();
        [$from, $to] = ActivityReport::range($organization, $this->pageFilters['period'] ?? null);
        $report = app(ActivityReport::class)->summarize($organization, $from, $to);
        $calls = $report['calls'];
        $texts = $report['texts'];
        $gifts = $report['gifts'];
        $bySource = collect($gifts['by_source'])
            ->sortDesc()
            ->map(fn (int $cents, string $source): string => (Donation::SOURCES[$source] ?? $source).' '.Donation::dollars($cents))
            ->implode(' · ');

        return [
            Stat::make('Calls in', number_format($calls['incoming']))
                ->description("{$calls['answered']} answered · {$calls['voicemail']} left a voicemail · {$calls['unanswered']} nobody answered"),
            Stat::make('Calls out', number_format($calls['outgoing']))
                ->description('Placed by the team from the app'),
            Stat::make('Texts in', number_format($texts['received']))
                ->description("{$texts['sent_by_staff']} replies from the team · {$texts['automatic']} automatic"),
            Stat::make('Voicemails', number_format($report['voicemails'])),
            Stat::make('New people', number_format($report['new_people']))
                ->description('Called or texted for the first time'),
            Stat::make('Gifts', Donation::dollars($gifts['total_cents']))
                ->description($gifts['count'] ? ($gifts['count'] === 1 ? '1 gift' : "{$gifts['count']} gifts").($bySource ? " · {$bySource}" : '') : 'No gifts yet')
                ->color('warning'),
        ];
    }
}
