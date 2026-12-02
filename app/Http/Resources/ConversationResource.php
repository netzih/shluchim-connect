<?php

namespace App\Http\Resources;

use App\Crm\CrmManager;
use App\Models\Conversation;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'phone_display' => PhoneNumber::display($this->phone),
            'name' => $this->contact_name,
            'crm' => [
                'connected' => CrmManager::for($this->organization) !== null,
                'status' => $this->crm_match_status,
                'contact_id' => $this->crm_contact_id,
                'url' => $this->crm_contact_id ? CrmManager::for($this->organization)?->contactUrl($this->crm_contact_id) : null,
            ],
            'status' => $this->status,
            'unread_count' => $this->unread_count,
            'last_activity_at' => $this->last_activity_at?->toIso8601String(),
            'last_preview' => $this->last_preview,
            'opted_out' => $this->isOptedOut(),
            'needs_reply' => $this->needsReply(),
            'blocked' => $this->isBlocked(),
            'assigned_to' => $this->assignedTo ? ['id' => $this->assignedTo->id, 'name' => $this->assignedTo->name] : null,
        ];
    }
}
