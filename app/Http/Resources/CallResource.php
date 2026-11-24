<?php

namespace App\Http\Resources;

use App\Models\Call;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Call
 */
class CallResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type' => 'call',
            'id' => $this->id,
            'direction' => $this->direction,
            'outcome' => $this->outcome,
            'duration' => $this->duration,
            'placed_by' => $this->user?->name,
            'logged_in_crm' => $this->crm_activity_id !== null,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
