<?php

namespace App\Services;

use App\Models\Call;
use App\Models\Donation;
use App\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * Counts what happened on an organization's line over a period: calls, texts, voicemails, new people and gifts.
 */
class ActivityReport
{
    public const PERIODS = [
        'this_week' => 'This week',
        'last_week' => 'Last week',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'last_30_days' => 'Last 30 days',
        'this_year' => 'This year',
    ];

    /**
     * The start and end of a period in the organization's time zone, as moments to compare stored times with.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function range(Organization $organization, ?string $period): array
    {
        $now = CarbonImmutable::now($organization->timezone);
        $weekStart = $now->startOfWeek(CarbonImmutable::SUNDAY);

        [$from, $to] = match ($period) {
            'last_week' => [$weekStart->subWeek(), $weekStart->subSecond()],
            'this_month' => [$now->startOfMonth(), $now],
            'last_month' => [$now->subMonthNoOverflow()->startOfMonth(), $now->startOfMonth()->subSecond()],
            'last_30_days' => [$now->subDays(29)->startOfDay(), $now],
            'this_year' => [$now->startOfYear(), $now],
            default => [$weekStart, $now],
        };

        return [$from->utc(), $to->utc()];
    }

    /**
     * @return array{
     *     calls: array{incoming: int, answered: int, voicemail: int, unanswered: int, outgoing: int},
     *     texts: array{received: int, sent_by_staff: int, automatic: int},
     *     voicemails: int,
     *     new_people: int,
     *     gifts: array{count: int, total_cents: int, by_source: array<string, int>},
     * }
     */
    public function summarize(Organization $organization, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $between = [$from, $to];
        $incoming = $organization->calls()->where('direction', 'inbound')->whereBetween('created_at', $between);
        $answered = (clone $incoming)->where('accepted', true)->count();
        $voicemail = (clone $incoming)->where('outcome', 'voicemail')->where('accepted', false)->count();
        $donations = (clone $incoming)->where('outcome', 'donation')->count();
        $incomingCount = (clone $incoming)->count();
        $messages = $organization->messages()->whereBetween('created_at', $between);
        $gifts = $organization->donations()->where('status', 'succeeded')->whereBetween('created_at', $between);

        return [
            'calls' => [
                'incoming' => $incomingCount,
                'answered' => $answered,
                'voicemail' => $voicemail,
                'unanswered' => max(0, $incomingCount - $answered - $voicemail - $donations),
                'outgoing' => $organization->calls()->where('direction', 'outbound')->whereIn('outcome', Call::OUTBOUND_REACHED)->whereBetween('created_at', $between)->count(),
            ],
            'texts' => [
                'received' => (clone $messages)->where('direction', 'inbound')->count(),
                'sent_by_staff' => (clone $messages)->where('direction', 'outbound')->whereNotNull('sent_by_user_id')->count(),
                'automatic' => (clone $messages)->where('direction', 'outbound')->whereNull('sent_by_user_id')->count(),
            ],
            'voicemails' => $organization->voicemails()->whereBetween('created_at', $between)->count(),
            'new_people' => $organization->conversations()->whereBetween('created_at', $between)->count(),
            'gifts' => [
                'count' => (clone $gifts)->count(),
                'total_cents' => (int) (clone $gifts)->sum('amount_cents'),
                'by_source' => (clone $gifts)->selectRaw('source, sum(amount_cents) as cents')->groupBy('source')->pluck('cents', 'source')->map(fn ($cents): int => (int) $cents)->all(),
            ],
        ];
    }

    public static function dollars(int $cents): string
    {
        return Donation::dollars($cents);
    }
}
