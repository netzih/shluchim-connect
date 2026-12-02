<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A text sent to everyone who joined the organization's announcements by texting JOIN.
 */
class Announcement extends Model
{
    use HasFactory;

    /**
     * Added to every announcement, as carriers require.
     */
    public const OPT_OUT_FOOTER = 'Reply STOP to opt out.';

    /**
     * One text segment holds 160 plain characters; this leaves room for the footer.
     */
    public const MAX_LENGTH = 300;

    protected $fillable = ['organization_id', 'user_id', 'body', 'recipients_count'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The text people receive: the organization's name, the message and how to opt out.
     */
    public static function textFor(Organization $organization, string $body): string
    {
        return "{$organization->name}: ".trim($body).' '.self::OPT_OUT_FOOTER;
    }
}
