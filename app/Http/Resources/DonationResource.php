<?php

namespace App\Http\Resources;

use App\Models\Donation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A gift as an entry in the donor's conversation.
 *
 * @mixin Donation
 */
class DonationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'type' => 'donation',
            'id' => $this->id,
            'status' => $this->status,
            'amount' => $this->amountForDisplay(),
            'source' => Donation::SOURCES[$this->source] ?? $this->source,
            'card' => $this->cardForDisplay(),
            'dedication' => $this->dedication,
            'receipt_sent' => $this->receipt_sent_at !== null,
            'logged_in_crm' => $this->crm_activity_id !== null,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
