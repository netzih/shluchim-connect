<?php

namespace App\Models;

use Database\Factories\PushSubscriptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One browser or Home Screen app that has allowed alerts for a user.
 */
class PushSubscription extends Model
{
    /** @use HasFactory<PushSubscriptionFactory> */
    use HasFactory;

    public const KINDS = ['texts', 'voicemails'];

    protected $fillable = ['user_id', 'endpoint', 'public_key', 'auth_token', 'content_encoding', 'notify_texts', 'notify_voicemails', 'device', 'last_sent_at'];

    protected $hidden = ['public_key', 'auth_token'];

    protected $attributes = [
        'content_encoding' => 'aes128gcm',
        'notify_texts' => true,
        'notify_voicemails' => true,
    ];

    protected function casts(): array
    {
        return [
            'notify_texts' => 'boolean',
            'notify_voicemails' => 'boolean',
            'last_sent_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
