<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Extension extends Model
{
    use HasFactory;

    protected $fillable = ['organization_id', 'digit', 'name', 'phone', 'also_ring', 'enabled'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'digit' => 'integer', 'also_ring' => 'array'];
    }

    /**
     * Most phones one menu key can ring at once. Twilio dials up to ten numbers together.
     */
    public const MAX_PHONES = 10;

    /**
     * Every phone this menu key rings at the same time: the main one, then the others in the group.
     *
     * @return list<string>
     */
    public function phonesToRing(): array
    {
        return array_values(array_unique(array_filter([$this->phone, ...($this->also_ring ?? [])])));
    }

    public function calls(): HasMany
    {
        return $this->hasMany(Call::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
