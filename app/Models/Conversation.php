<?php

namespace App\Models;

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
    use HasFactory;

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

    /**
     * Records new inbound activity: bumps it to the top, marks it unread and reopens it if archived.
     */
    public function recordInbound(string $preview): void
    {
        $this->forceFill([
            'status' => 'open',
            'unread_count' => $this->unread_count + 1,
            'last_activity_at' => now(),
            'last_preview' => Str::limit($preview, 120),
        ])->save();
    }

    public function recordOutbound(string $preview): void
    {
        $this->forceFill([
            'last_activity_at' => now(),
            'last_preview' => Str::limit($preview, 120),
        ])->save();
    }

    public function isOptedOut(): bool
    {
        return $this->opted_out_at !== null;
    }
}
