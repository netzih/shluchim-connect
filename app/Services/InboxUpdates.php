<?php

namespace App\Services;

use App\Events\InboxChanged;
use Throwable;

/**
 * Collects inbox changes made during one request, job or command and announces them once at the end.
 *
 * One incoming text saves the conversation, the message and the call several times; this sends a single
 * update instead, after the response has gone out, so a slow or stopped Reverb server never delays a webhook.
 */
class InboxUpdates
{
    /**
     * @var array<int, array{conversations: array<int, true>, voicemails: bool}>
     */
    private array $pending = [];

    public function record(int $organizationId, ?int $conversationId, bool $voicemailChanged = false): void
    {
        $this->pending[$organizationId] ??= ['conversations' => [], 'voicemails' => false];

        if ($conversationId !== null) {
            $this->pending[$organizationId]['conversations'][$conversationId] = true;
        }

        if ($voicemailChanged) {
            $this->pending[$organizationId]['voicemails'] = true;
        }
    }

    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $organizationId => $changes) {
            try {
                InboxChanged::dispatch($organizationId, array_keys($changes['conversations']), $changes['voicemails']);
            } catch (Throwable $e) {
                // Live updates are a convenience: inboxes still poll, so a broadcast failure must not break anything.
                report($e);
            }
        }
    }

    /**
     * Where the inbox's browser connects for live updates, or null when live updates are off.
     *
     * A null host, port or scheme means "the same as the page", which suits Reverb behind the site's own proxy.
     *
     * @return array{key: string, host: ?string, port: ?int, scheme: ?string, path: string}|null
     */
    public static function clientSettings(): ?array
    {
        $key = config('broadcasting.connections.reverb.key');

        if (config('broadcasting.default') !== 'reverb' || blank($key)) {
            return null;
        }

        $client = config('broadcasting.connections.reverb.client', []);

        return [
            'key' => $key,
            'host' => $client['host'] ?? null,
            'port' => filled($client['port'] ?? null) ? (int) $client['port'] : null,
            'scheme' => $client['scheme'] ?? null,
            'path' => (string) ($client['path'] ?? ''),
        ];
    }
}
