<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Everything exchanged with one outside phone number: texts, voicemails and calls.
 */
class Conversation extends Model
{
    use AnnouncesInboxChanges, HasFactory;

    /**
     * How long a donate-page link keeps working.
     */
    public const GIVE_LINK_DAYS = 14;

    protected $fillable = [
        'organization_id', 'phone', 'contact_name', 'crm_contact_id', 'crm_match_status', 'crm_matched_at',
        'status', 'unread_count', 'last_activity_at', 'last_preview', 'opted_out_at',
    ];

    protected $attributes = [
        'status' => 'open',
        'unread_count' => 0,
    ];

    protected function casts(): array
    {
        return [
            'crm_matched_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'awaiting_reply_since' => 'datetime',
            'blocked_at' => 'datetime',
            'subscribed_at' => 'datetime',
            'pending_gift_at' => 'datetime',
            'give_token_at' => 'datetime',
            'pending_gift_cents' => 'integer',
            'unread_count' => 'integer',
        ];
    }

    public static function forPhone(Organization $organization, string $phone): self
    {
        return self::firstOrCreate(['organization_id' => $organization->id, 'phone' => $phone]);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function voicemails(): HasMany
    {
        return $this->hasMany(Voicemail::class);
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ConversationNote::class);
    }

    /**
     * Records new inbound activity: bumps it to the top, marks it unread and reopens it if archived.
     * A text or voicemail also waits for a reply; a gift doesn't.
     */
    public function recordInbound(string $preview, bool $needsReply = true): void
    {
        $this->forceFill([
            'status' => 'open',
            'unread_count' => $this->unread_count + 1,
            'last_activity_at' => now(),
            'last_preview' => Str::limit($preview, 120),
            'awaiting_reply_since' => $needsReply ? ($this->awaiting_reply_since ?? now()) : $this->awaiting_reply_since,
        ])->save();
    }

    /**
     * Records something sent to this person. A text or call from a staff member answers them; an automatic text doesn't.
     */
    public function recordOutbound(string $preview, bool $byStaff = false): void
    {
        $this->forceFill([
            'last_activity_at' => now(),
            'last_preview' => Str::limit($preview, 120),
            'awaiting_reply_since' => $byStaff ? null : $this->awaiting_reply_since,
        ])->save();

        if ($byStaff) {
            Call::query()->missed()->where('organization_id', $this->organization_id)->where('from', $this->phone)->update(['handled_at' => now()]);
        }
    }

    public function needsReply(): bool
    {
        return $this->status === 'open' && $this->awaiting_reply_since !== null;
    }

    /**
     * The donate-page link for this donor. It ties the gift to this conversation; it shows nothing personal
     * and is renewed after LINK_DAYS so an old, forwarded link can't save a card here.
     */
    public function giveUrl(?int $amountCents = null): string
    {
        if (! $this->give_token || $this->give_token_at?->lessThan(now()->subDays(self::GIVE_LINK_DAYS - 1))) {
            $this->forceFill(['give_token' => Str::random(12), 'give_token_at' => now()])->save();
        }

        return route('give.show', array_filter([
            'organization' => $this->organization->slug,
            'd' => $this->give_token,
            'amount' => $amountCents ? rtrim(rtrim(number_format($amountCents / 100, 2, '.', ''), '0'), '.') : null,
        ]));
    }

    public static function forGiveToken(Organization $organization, ?string $token): ?self
    {
        if (! $token) {
            return null;
        }

        return $organization->conversations()
            ->where('give_token', $token)
            ->where('give_token_at', '>=', now()->subDays(self::GIVE_LINK_DAYS))
            ->first();
    }

    /**
     * The card this donor saved with the organization's current processor, if any.
     */
    public function savedCardForCurrentProcessor(): ?SavedCard
    {
        return $this->savedCards()->where('processor', $this->organization->payment_processor)->first();
    }

    public function savedCards(): HasMany
    {
        return $this->hasMany(SavedCard::class);
    }

    public function donations(): HasMany
    {
        return $this->hasMany(Donation::class);
    }

    public function recurringGifts(): HasMany
    {
        return $this->hasMany(RecurringGift::class);
    }

    public function isBlocked(): bool
    {
        return $this->blocked_at !== null;
    }

    /**
     * Whether calls and texts from this number should be turned away.
     */
    public static function isBlockedNumber(Organization $organization, ?string $phone): bool
    {
        $phone = PhoneNumber::toE164($phone);

        return $phone !== null && $organization->conversations()->where('phone', $phone)->whereNotNull('blocked_at')->exists();
    }

    /**
     * Blocks this number: its calls are turned away and its texts are kept out of the inbox, with no alerts.
     */
    public function block(): void
    {
        $this->forceFill(['blocked_at' => now(), 'status' => 'archived', 'unread_count' => 0, 'awaiting_reply_since' => null])->save();
        Call::query()->missed()->where('organization_id', $this->organization_id)->where('from', $this->phone)->update(['handled_at' => now()]);
    }

    public function unblock(): void
    {
        $this->forceFill(['blocked_at' => null])->save();
    }

    public function isOptedOut(): bool
    {
        return $this->opted_out_at !== null;
    }
}
