<?php

namespace App\Services;

use App\Enums\LineStatus;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PhpZmanim\JewishDate;
use PhpZmanim\Zman;

/**
 * Decides whether an organization's line is open, closed for the night, or closed for Shabbos / Yom Tov.
 */
class LineSchedule
{
    public function statusAt(Organization $organization, ?CarbonInterface $moment = null): LineStatus
    {
        $now = CarbonImmutable::instance($moment ?? now())->setTimezone($organization->timezone);

        if ($organization->shabbos_mode && $this->isShabbosOrYomTov($organization, $now)) {
            return LineStatus::Shabbos;
        }

        return $this->isWithinOfficeHours($organization, $now) ? LineStatus::Open : LineStatus::AfterHours;
    }

    /**
     * When today's office hours end, if the line is open for office hours right now.
     */
    public function closesAt(Organization $organization, ?CarbonInterface $moment = null): ?CarbonImmutable
    {
        $now = CarbonImmutable::instance($moment ?? now())->setTimezone($organization->timezone);

        if ($this->statusAt($organization, $now) !== LineStatus::Open) {
            return null;
        }

        $hours = ($organization->office_hours ?? Organization::DEFAULT_OFFICE_HOURS)[(string) $now->isoWeekday()];

        return $now->setTimeFromTimeString($hours[1]);
    }

    public function isWithinOfficeHours(Organization $organization, CarbonImmutable $now): bool
    {
        $hours = ($organization->office_hours ?? Organization::DEFAULT_OFFICE_HOURS)[(string) $now->isoWeekday()] ?? null;

        if (! is_array($hours) || count($hours) !== 2) {
            return false;
        }

        $current = $now->format('H:i');

        return $current >= $hours[0] && $current < $hours[1];
    }

    /**
     * True from candle lighting until havdalah on Shabbos and on Yom Tov days when melacha is forbidden.
     */
    public function isShabbosOrYomTov(Organization $organization, CarbonImmutable $now): bool
    {
        $jewishDate = JewishDate::createFromDate($now->year, $now->month, $now->day, $organization->in_israel);

        if ($organization->latitude === null || $organization->longitude === null) {
            // Without a location, fall back to the whole civil day.
            return $jewishDate->isAssurBemelacha();
        }

        $zman = Zman::create($now->year, $now->month, $now->day, $organization->latitude, $organization->longitude, 0, $organization->timezone);
        $sunset = $zman->getSeaLevelSunset();

        if ($sunset === null) {
            return $jewishDate->isAssurBemelacha();
        }

        $candleLighting = CarbonImmutable::instance($sunset)->subMinutes($organization->candle_lighting_minutes);

        if ($jewishDate->hasCandleLighting() && $now->greaterThanOrEqualTo($candleLighting)) {
            return true;
        }

        if (! $jewishDate->isAssurBemelacha()) {
            return false;
        }

        $havdalah = $organization->havdalah_minutes !== null
            ? CarbonImmutable::instance($sunset)->addMinutes($organization->havdalah_minutes)
            : CarbonImmutable::instance($zman->getTzaisGeonim8Point5Degrees() ?? $sunset->copy()->addMinutes(50));

        return $now->lessThan($havdalah);
    }
}
