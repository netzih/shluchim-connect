<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Call extends Model
{
    use AnnouncesInboxChanges;

    /**
     * Outbound call outcomes. "Connected", "no-answer", "busy", "failed" and "canceled" describe the person called;
     * the others mean the call never got past the staff member's own phone.
     */
    public const OUTBOUND_REACHED = ['connected', 'no-answer', 'busy', 'failed', 'canceled'];

    protected $fillable = ['organization_id', 'conversation_id', 'call_sid', 'direction', 'from', 'to', 'extension_id', 'user_id', 'status', 'outcome', 'texted_back_at', 'handled_at', 'accepted', 'duration', 'crm_activity_id'];

    protected $attributes = [
        'direction' => 'inbound',
    ];

    protected function casts(): array
    {
        return ['accepted' => 'boolean', 'texted_back_at' => 'datetime', 'handled_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function extension(): BelongsTo
    {
        return $this->belongsTo(Extension::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * How long a missed call stays on the Missed calls list if nobody calls or texts back.
     */
    public const MISSED_DAYS = 7;

    /**
     * What a caller heard when nobody answered, by outcome.
     *
     * @var array<string, string>
     */
    public const MISSED_OUTCOMES = [
        'after_hours' => 'Called after hours',
        'shabbos' => 'Called during Shabbos',
        'closed' => 'Called on a closed day',
        'voicemail' => 'Went to voicemail',
        'emergency' => 'The emergency line didn’t answer',
    ];

    /**
     * Finished incoming calls nobody answered, that nobody has called or texted back or cleared yet.
     *
     * @param  Builder<Call>  $query
     */
    public function scopeMissed(Builder $query): void
    {
        $query->where('direction', 'inbound')
            ->where('accepted', false)
            ->where(fn (Builder $query) => $query->whereNull('outcome')->orWhereNotIn('outcome', ['answered', 'donation']))
            ->where(fn (Builder $query) => $query->whereNull('status')->orWhereNotIn('status', ['queued', 'ringing', 'in-progress']))
            ->whereNull('handled_at')
            ->where('created_at', '>=', now()->subDays(self::MISSED_DAYS));
    }

    public function missedOutcomeLabel(): string
    {
        return self::MISSED_OUTCOMES[$this->outcome] ?? 'Hung up before reaching anyone';
    }

    public function isOutbound(): bool
    {
        return $this->direction === 'outbound';
    }

    /**
     * Whether the person being called was actually dialed, so the attempt belongs in the CRM.
     */
    public function reachedTheOtherPerson(): bool
    {
        return $this->isOutbound() && in_array($this->outcome, self::OUTBOUND_REACHED, true);
    }

    public function voicemail(): HasOne
    {
        return $this->hasOne(Voicemail::class);
    }
}
