<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\RecurringGiftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A monthly gift charged by this app to a saved card. Declines are retried a few days apart, then the gift
 * pauses until the donor updates the card through their manage link.
 */
class RecurringGift extends Model
{
    /** @use HasFactory<RecurringGiftFactory> */
    use HasFactory;

    public const MAX_FAILED_ATTEMPTS = 3;

    public const RETRY_DAYS = 3;

    protected $fillable = [
        'organization_id', 'conversation_id', 'saved_card_id', 'amount_cents', 'day_of_month', 'next_charge_on', 'status',
        'failed_attempts', 'donor_name', 'donor_email', 'dedication', 'manage_token', 'last_charged_at', 'cancelled_at',
    ];

    protected $hidden = ['manage_token'];

    protected $attributes = [
        'status' => 'active',
        'failed_attempts' => 0,
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'day_of_month' => 'integer',
            'failed_attempts' => 'integer',
            'next_charge_on' => 'date',
            'last_charged_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (RecurringGift $gift): void {
            $gift->manage_token ??= Str::random(40);
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function savedCard(): BelongsTo
    {
        return $this->belongsTo(SavedCard::class);
    }

    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    /**
     * The charge day in the month after $from, e.g. the 15th of next month.
     */
    public function nextMonthlyDate(CarbonInterface $from): CarbonImmutable
    {
        return CarbonImmutable::instance($from)->startOfMonth()->addMonthNoOverflow()->day($this->day_of_month);
    }

    public function manageUrl(): string
    {
        return route('give.monthly', ['organization' => $this->organization->slug, 'token' => $this->manage_token]);
    }

    public function amountForDisplay(): string
    {
        return Donation::dollars($this->amount_cents);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
