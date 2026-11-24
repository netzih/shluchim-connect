<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A donor's card saved with one organization's processor, so "GIVE 36" by text can charge it.
 * Cards belong to the organization's merchant account and are never shared with other organizations.
 */
class SavedCard extends Model
{
    protected $fillable = ['organization_id', 'conversation_id', 'processor', 'reference', 'brand', 'last4', 'exp_month', 'exp_year', 'email', 'name'];

    protected $hidden = ['reference'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function label(): string
    {
        return trim(($this->brand ?? 'Card').' ending '.$this->last4);
    }

    public function isExpired(): bool
    {
        if (! $this->exp_month || ! $this->exp_year) {
            return false;
        }

        return now()->greaterThan(now()->setDate((int) $this->exp_year, (int) $this->exp_month, 1)->endOfMonth());
    }
}
