<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells open inboxes of one organization that something changed, so they reload just those parts.
 *
 * It carries only ids, never message text: the inbox fetches the details through the API it already uses.
 */
class InboxChanged implements ShouldBroadcastNow
{
    use Dispatchable;

    /**
     * @param  list<int>  $conversationIds
     */
    public function __construct(
        public int $organizationId,
        public array $conversationIds,
        public bool $voicemailsChanged,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('organizations.'.$this->organizationId)];
    }

    public function broadcastAs(): string
    {
        return 'inbox.changed';
    }

    /**
     * @return array{conversations: list<int>, voicemails: bool}
     */
    public function broadcastWith(): array
    {
        return [
            'conversations' => $this->conversationIds,
            'voicemails' => $this->voicemailsChanged,
        ];
    }
}
