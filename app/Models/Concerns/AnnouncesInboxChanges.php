<?php

namespace App\Models\Concerns;

use App\Models\Conversation;
use App\Models\Voicemail;
use App\Services\InboxUpdates;
use Illuminate\Database\Eloquent\Model;

/**
 * Lets open inboxes know when a record they show is added, changed or removed.
 *
 * @mixin Model
 */
trait AnnouncesInboxChanges
{
    public static function bootAnnouncesInboxChanges(): void
    {
        // "updated" fires only when a save actually changed something.
        foreach (['created', 'updated', 'deleted'] as $event) {
            static::$event(function (Model $model): void {
                $model->announceInboxChange();
            });
        }
    }

    protected function announceInboxChange(): void
    {
        $organizationId = $this->getAttribute('organization_id');

        if ($organizationId === null) {
            return;
        }

        app(InboxUpdates::class)->record(
            (int) $organizationId,
            $this instanceof Conversation ? $this->getKey() : $this->getAttribute('conversation_id'),
            $this instanceof Voicemail,
        );
    }
}
