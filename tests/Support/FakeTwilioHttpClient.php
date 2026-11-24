<?php

namespace Tests\Support;

use Twilio\AuthStrategy\AuthStrategy;
use Twilio\Http\Client;
use Twilio\Http\Response;

/**
 * Answers Twilio SDK requests with canned JSON, keyed by a substring of the request URL.
 */
class FakeTwilioHttpClient implements Client
{
    /** @var list<array{method: string, url: string, data: array<string, mixed>}> */
    public array $requests = [];

    /**
     * @param  array<string, array<string, mixed>>  $responses  URL substring => JSON body
     */
    public function __construct(private array $responses = []) {}

    public function request(string $method, string $url, array $params = [], array $data = [], array $headers = [], ?string $user = null, ?string $password = null, ?int $timeout = null, ?AuthStrategy $authStrategy = null): Response
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'data' => $data];

        foreach ($this->responses as $needle => $body) {
            if (str_contains($url, $needle)) {
                return new Response(200, json_encode($body));
            }
        }

        return new Response(404, json_encode(['code' => 20404, 'message' => 'Not found', 'status' => 404]));
    }
}
