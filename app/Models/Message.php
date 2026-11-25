<?php

namespace App\Models;

use App\Models\Concerns\AnnouncesInboxChanges;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{
    use AnnouncesInboxChanges, HasFactory;

    protected $fillable = [
        'organization_id', 'conversation_id', 'direction', 'body', 'media', 'provider_sid', 'status',
        'error_code', 'sent_by_user_id', 'automation', 'crm_activity_id', 'crm_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'media' => 'array',
            'crm_synced_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }

    public function isInbound(): bool
    {
        return $this->direction === 'inbound';
    }
}
