<?php

namespace App\Http\Resources;

use App\Models\Message;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type' => 'message',
            'id' => $this->id,
            'direction' => $this->direction,
            'body' => $this->body,
            'media' => collect($this->media ?? [])->keys()->map(fn (int $index): array => [
                'url' => route('api.v1.messages.media', ['organization' => $this->organization, 'message' => $this->resource, 'index' => $index]),
                'content_type' => $this->media[$index]['content_type'] ?? null,
            ])->all(),
            'status' => $this->status,
            'error_code' => $this->error_code,
            'sent_by' => $this->sentBy?->name ?? ($this->automation ? 'Automatic text' : null),
            'logged_in_crm' => $this->crm_activity_id !== null,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
