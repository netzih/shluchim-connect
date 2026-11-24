<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * Signs test webhooks the way Telnyx does: Ed25519 over "{timestamp}|{raw body}", with a keypair made per test.
 */
trait SignsTelnyxWebhooks
{
    protected string $telnyxSecretKey;

    /**
     * Base64 public key, as an organization pastes it from the Telnyx portal.
     */
    protected string $telnyxPublicKey;

    protected function makeTelnyxKeys(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->telnyxSecretKey = sodium_crypto_sign_secretkey($pair);
        $this->telnyxPublicKey = base64_encode(sodium_crypto_sign_publickey($pair));
    }

    /**
     * @return array<string, string>
     */
    protected function telnyxSignatureHeaders(string $body, ?int $timestamp = null, ?string $secretKey = null): array
    {
        $timestamp = (string) ($timestamp ?? time());

        return [
            'telnyx-signature-ed25519' => base64_encode(sodium_crypto_sign_detached("{$timestamp}|{$body}", $secretKey ?? $this->telnyxSecretKey)),
            'telnyx-timestamp' => $timestamp,
        ];
    }

    /**
     * A TeXML callback: form-encoded, like Twilio's.
     *
     * @param  array<string, string>  $params
     * @param  array<string, string>|null  $headers  replaces the signature headers when given
     */
    protected function telnyxFormPost(string $url, array $params, ?array $headers = null): TestResponse
    {
        $body = http_build_query($params);
        $headers ??= $this->telnyxSignatureHeaders($body);

        return $this->call('POST', $url, $params, [], [], $this->transformHeadersToServerVars([
            ...$headers,
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]), $body);
    }

    /**
     * A messaging event: JSON.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>|null  $headers  replaces the signature headers when given
     */
    protected function telnyxJsonPost(string $url, array $payload, ?array $headers = null): TestResponse
    {
        $body = json_encode($payload);
        $headers ??= $this->telnyxSignatureHeaders($body);

        return $this->call('POST', $url, [], [], [], $this->transformHeadersToServerVars([
            ...$headers,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ]), $body);
    }
}
