<?php

namespace App\Http\Controllers\Telnyx;

use App\Http\Controllers\Controller;
use App\Jobs\StoreMessageMedia;
use App\Models\Organization;
use App\Services\InboundMessages;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Telnyx texting events for an organization: incoming texts (message.received) and delivery updates for texts it
 * sent (message.sent, message.finalized). Telnyx sends them all as JSON to one URL.
 */
class MessagingController extends Controller
{
    /**
     * Telnyx delivery statuses in the words the inbox already uses (Twilio's).
     *
     * @var array<string, string>
     */
    private const STATUSES = [
        'sending_failed' => 'failed',
        'delivery_failed' => 'undelivered',
        'delivery_unconfirmed' => 'sent',
    ];

    public function __construct(private InboundMessages $inbound) {}

    public function __invoke(Request $request, Organization $organization): Response
    {
        $payload = (array) $request->input('data.payload', []);

        match ($request->input('data.event_type')) {
            'message.received' => $this->received($organization, $payload),
            'message.sent', 'message.finalized' => $this->delivery($organization, $payload),
            default => null,
        };

        return response('', 204);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function received(Organization $organization, array $payload): void
    {
        $media = collect($payload['media'] ?? [])
            ->filter(fn ($item): bool => is_array($item) && filled($item['url'] ?? null))
            ->take(10)
            ->map(fn (array $item): array => ['url' => (string) $item['url'], 'content_type' => (string) ($item['content_type'] ?? '')])
            ->values()
            ->all();

        $message = $this->inbound->receive(
            $organization,
            (string) data_get($payload, 'from.phone_number'),
            (string) ($payload['text'] ?? ''),
            $media,
            (string) ($payload['id'] ?? ''),
        );

        if ($message->wasRecentlyCreated && $media) {
            // Telnyx media links expire after 30 days, so keep a copy.
            dispatch(new StoreMessageMedia($message))->afterResponse();
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function delivery(Organization $organization, array $payload): void
    {
        $status = (string) data_get($payload, 'to.0.status', '');

        if ($status === '' || blank($payload['id'] ?? null)) {
            return;
        }

        $this->inbound->updateStatus(
            $organization,
            (string) $payload['id'],
            self::STATUSES[$status] ?? $status,
            data_get($payload, 'errors.0.code') !== null ? (string) data_get($payload, 'errors.0.code') : null,
        );
    }
}
