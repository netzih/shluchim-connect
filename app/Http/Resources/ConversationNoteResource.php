<?php

namespace App\Http\Resources;

use App\Models\ConversationNote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ConversationNote
 */
class ConversationNoteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type' => 'note',
            'id' => $this->id,
            'body' => $this->body,
            'written_by' => $this->user?->name,
            'mine' => $this->user_id !== null && $this->user_id === $request->user()?->id,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
