<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use Database\Factories\DonationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One gift, whether it went through or not. "unknown" means the processor gave no reliable answer
 * (a timeout or server error), so staff must check the processor's dashboard before anyone tries again.
 */
class Donation extends Model
{
    /** @use HasFactory<DonationFactory> */
    use AnnouncesInboxChanges, HasFactory;

    public const SOURCES = ['web' => 'Donate page', 'text' => 'Text', 'phone' => 'Phone', 'monthly' => 'Monthly'];

    protected $fillable = [
        'reference', 'organization_id', 'conversation_id', 'call_id', 'recurring_gift_id', 'source', 'processor', 'amount_cents', 'status',
        'charge_id', 'card_brand', 'card_last4', 'donor_name', 'donor_email', 'donor_phone', 'dedication',
        'failure_message', 'receipt_sent_at', 'crm_activity_id', 'receipt_url',
    ];

    protected $attributes = [
        'status' => 'pending',
    ];

    /**
     * What to tell the donor about this attempt (set after charging; not stored).
     */
    public ?string $donorMessage = null;

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'receipt_sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Donation $donation): void {
            $donation->reference ??= (string) Str::uuid();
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

    public function call(): BelongsTo
    {
        return $this->belongsTo(Call::class);
    }

    public function recurringGift(): BelongsTo
    {
        return $this->belongsTo(RecurringGift::class);
    }

    public function succeeded(): bool
    {
        return $this->status === 'succeeded';
    }

    /**
     * "$36" or "$36.50".
     */
    public function amountForDisplay(): string
    {
        return self::dollars($this->amount_cents);
    }

    public static function dollars(int $cents): string
    {
        return '$'.($cents % 100 === 0 ? number_format($cents / 100) : number_format($cents / 100, 2));
    }

    public function cardForDisplay(): ?string
    {
        return $this->card_last4 ? trim(($this->card_brand ?? 'Card').' ending '.$this->card_last4) : null;
    }
}
