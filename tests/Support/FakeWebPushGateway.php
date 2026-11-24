<?php

namespace Tests\Support;

use App\Services\WebPushGateway;

class FakeWebPushGateway extends WebPushGateway
{
    /** @var list<array{endpoints: list<string>, payload: array<string, mixed>}> */
    public array $sent = [];

    /** @var list<string> */
    public array $expire = [];

    public function isConfigured(): bool
    {
        return true;
    }

    public function publicKey(): ?string
    {
        return 'test-public-key';
    }

    public function send(iterable $subscriptions, array $payload): array
    {
        $endpoints = collect($subscriptions)->pluck('endpoint')->all();
        $this->sent[] = ['endpoints' => $endpoints, 'payload' => $payload];

        return array_values(array_intersect($this->expire, $endpoints));
    }
}
