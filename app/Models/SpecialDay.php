<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use PhpZmanim\JewishDate;
use PhpZmanim\Torah\YomTov;

/**
 * A day the organization is closed, or open with a holiday greeting. Either set dates, or a Jewish holiday
 * that comes back every year. Days are whole calendar days in the organization's time zone.
 */
class SpecialDay extends Model
{
    use HasFactory;

    public const KINDS = [
        'closed' => 'Closed',
        'greeting' => 'Holiday greeting',
    ];

    /**
     * Holidays a special day can repeat on, with the calendar days each covers.
     *
     * @var array<string, array{label: string, days: list<YomTov>}>
     */
    public const HOLIDAYS = [
        'rosh_hashana' => ['label' => 'Rosh Hashana', 'days' => [YomTov::ROSH_HASHANA]],
        'yom_kippur' => ['label' => 'Yom Kippur', 'days' => [YomTov::YOM_KIPPUR]],
        'sukkos' => ['label' => 'Sukkos, all of it', 'days' => [YomTov::SUCCOS, YomTov::CHOL_HAMOED_SUCCOS, YomTov::HOSHANA_RABBA, YomTov::SHEMINI_ATZERES, YomTov::SIMCHAS_TORAH]],
        'chol_hamoed_sukkos' => ['label' => 'Chol Hamoed Sukkos', 'days' => [YomTov::CHOL_HAMOED_SUCCOS, YomTov::HOSHANA_RABBA]],
        'chanukah' => ['label' => 'Chanukah', 'days' => [YomTov::CHANUKAH]],
        'tu_bishvat' => ['label' => 'Tu B’Shvat', 'days' => [YomTov::TU_BESHVAT]],
        'purim' => ['label' => 'Purim', 'days' => [YomTov::PURIM]],
        'pesach' => ['label' => 'Pesach, all of it', 'days' => [YomTov::PESACH, YomTov::CHOL_HAMOED_PESACH]],
        'chol_hamoed_pesach' => ['label' => 'Chol Hamoed Pesach', 'days' => [YomTov::CHOL_HAMOED_PESACH]],
        'lag_baomer' => ['label' => 'Lag Ba’omer', 'days' => [YomTov::LAG_BAOMER]],
        'shavuos' => ['label' => 'Shavuos', 'days' => [YomTov::SHAVUOS]],
        'tisha_bav' => ['label' => 'Tisha B’Av', 'days' => [YomTov::TISHA_BEAV]],
    ];

    protected $fillable = ['organization_id', 'name', 'kind', 'starts_on', 'ends_on', 'holiday', 'message', 'audio', 'enabled'];

    protected $attributes = [
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'enabled' => 'boolean',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isClosure(): bool
    {
        return $this->kind === 'closed';
    }

    /**
     * Whether this special day covers the given calendar day.
     */
    public function occursOn(CarbonInterface $day, bool $inIsrael): bool
    {
        if ($this->holiday) {
            $holiday = self::HOLIDAYS[$this->holiday] ?? null;
            $yomTov = JewishDate::createFromDate($day->year, $day->month, $day->day, $inIsrael)->getYomTov();

            return $holiday !== null && in_array($yomTov, $holiday['days'], true);
        }

        if (! $this->starts_on) {
            return false;
        }

        $date = $day->format('Y-m-d');

        return $date >= $this->starts_on->format('Y-m-d') && $date <= ($this->ends_on ?? $this->starts_on)->format('Y-m-d');
    }

    /**
     * The next day (from today) this special day covers, to show when it will next play.
     */
    public function nextOccurrence(CarbonInterface $from, bool $inIsrael): ?CarbonImmutable
    {
        $day = CarbonImmutable::instance($from)->startOfDay();

        if (! $this->holiday) {
            $end = $this->ends_on ?? $this->starts_on;

            return $end && $end->greaterThanOrEqualTo($day) ? ($this->starts_on->greaterThan($day) ? $this->starts_on : $day) : null;
        }

        for ($i = 0; $i < 400; $i++) {
            if ($this->occursOn($day, $inIsrael)) {
                return $day;
            }
            $day = $day->addDay();
        }

        return null;
    }

    /**
     * What callers hear: the recording if there is one, else the typed message, else a sensible default.
     */
    public function messageText(Organization $organization): string
    {
        if (filled($this->message)) {
            return $this->message;
        }

        return $this->isClosure()
            ? "Thank you for calling {$organization->name}. Our office is closed today for {$this->name}."
            : "Thank you for calling {$organization->name}, and happy {$this->name}!";
    }

    public function audioUrl(): ?string
    {
        return $this->audio ? Storage::disk('public')->url($this->audio) : null;
    }
}
