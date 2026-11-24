<?php

namespace App\Payments;

use App\Models\Organization;
use App\Models\SavedCard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Payarc\AmbiguousGatewayException;
use Payarc\Amount;
use Payarc\CardDetails;
use Payarc\Charge;
use Payarc\DonorMessage;
use Payarc\GatewayClient;
use Payarc\GatewayException;

/**
 * PayArc through chabadrichmond/payarc-php: Hosted Fields tokens, one PayArc customer per saved card, and
 * PayArc's own receipts turned off (the app or the CRM sends them).
 */
class PayarcGateway implements PaymentGateway
{
    public const KEY = 'payarc';

    private GatewayClient $client;

    public function __construct(private Organization $organization)
    {
        $this->client = new GatewayClient(
            (string) $organization->payarc_bearer_token,
            $organization->payarc_sandbox ? GatewayClient::SANDBOX_URL : GatewayClient::LIVE_URL,
            $this->transport(...),
            'shluchim-connect/1.0',
        );
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return 'PayArc';
    }

    public function verifyCredentials(): void
    {
        $this->client->verifyCredentials();
        $this->client->verifyClientId((string) $this->organization->payarc_client_id, $this->portal());
    }

    public function browserConfig(): array
    {
        return [
            'processor' => self::KEY,
            'public_key' => (string) $this->organization->payarc_client_id,
            'script_url' => $this->portal().'/js/iframeprocess.js',
        ];
    }

    public function chargeToken(string $token, int $amountCents, string $reference, array $donor, string $description): ChargeResult
    {
        return $this->attempt(fn (): array => $this->client->chargeToken($token, Amount::fromCents($amountCents), $this->options($reference, $donor, $description)));
    }

    public function saveAndCharge(string $token, int $amountCents, string $reference, array $donor, string $description): ChargeResult
    {
        try {
            $saved = $this->client->saveCard($token, $this->customer($donor));
        } catch (AmbiguousGatewayException $exception) {
            return ChargeResult::unknown($exception->getMessage());
        } catch (GatewayException $exception) {
            return $this->declined($exception->getResponseData() ?: ['error' => $exception->getMessage()]);
        }

        // A token is single-use, so the first gift is charged to the card just saved.
        $result = $this->attempt(fn (): array => $this->client->chargeCard($saved['reference'], Amount::fromCents($amountCents), $this->options($reference, $donor, $description)));

        $card = $saved['card'];

        return new ChargeResult(
            status: $result->status,
            chargeId: $result->chargeId,
            brand: $result->brand ?? $card['brand'],
            last4: $result->last4 ?? $card['last4'],
            donorMessage: $result->donorMessage,
            gatewayMessage: $result->gatewayMessage,
            savedCard: [
                'reference' => $saved['reference'],
                'brand' => $card['brand'],
                'last4' => $card['last4'],
                'exp_month' => $card['exp_month'],
                'exp_year' => $card['exp_year'],
            ],
        );
    }

    public function saveCard(string $token, string $reference, array $donor): ChargeResult
    {
        try {
            $saved = $this->client->saveCard($token, $this->customer($donor));
        } catch (AmbiguousGatewayException $exception) {
            return ChargeResult::unknown($exception->getMessage());
        } catch (GatewayException $exception) {
            return $this->declined($exception->getResponseData() ?: ['error' => $exception->getMessage()]);
        }

        $card = $saved['card'];

        return new ChargeResult(ChargeResult::SUCCEEDED, brand: $card['brand'], last4: $card['last4'], savedCard: [
            'reference' => $saved['reference'],
            'brand' => $card['brand'],
            'last4' => $card['last4'],
            'exp_month' => $card['exp_month'],
            'exp_year' => $card['exp_year'],
        ]);
    }

    public function chargeSavedCard(SavedCard $card, int $amountCents, string $reference, string $description): ChargeResult
    {
        return $this->attempt(fn (): array => $this->client->chargeCard($card->reference, Amount::fromCents($amountCents), $this->options($reference, ['email' => $card->email], $description)));
    }

    /**
     * @param  callable(): array  $charge
     */
    private function attempt(callable $charge): ChargeResult
    {
        try {
            $response = $charge();
        } catch (AmbiguousGatewayException $exception) {
            return ChargeResult::unknown($exception->getMessage());
        } catch (GatewayException $exception) {
            return $this->declined($exception->getResponseData() ?: ['error' => $exception->getMessage()]);
        }

        return match (Charge::outcome($response)) {
            Charge::APPROVED => $this->approved($response),
            Charge::DECLINED => $this->declined($response),
            // Partial approvals, reversals and duplicate codes need a person to look at the PayArc dashboard.
            default => ChargeResult::unknown('PayArc returned '.Charge::outcome($response).' for this charge.'),
        };
    }

    private function approved(array $response): ChargeResult
    {
        $card = CardDetails::fromResponse(Charge::unwrap($response));

        return new ChargeResult(ChargeResult::SUCCEEDED, Charge::id($response), $card['brand'], $card['last4']);
    }

    private function declined(array $response): ChargeResult
    {
        $message = DonorMessage::fromResponse($response);

        return new ChargeResult(ChargeResult::DECLINED, donorMessage: $message['donor'], gatewayMessage: $message['gateway']);
    }

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $donor
     * @return array<string, mixed>
     */
    private function options(string $reference, array $donor, string $description): array
    {
        return [
            'reference' => $reference,
            'description' => $description,
            'email' => $donor['email'] ?? null,
            'phone' => $donor['phone'] ?? null,
            'metadata' => ['organization' => $this->organization->slug],
        ];
    }

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $donor
     * @return array<string, string>
     */
    private function customer(array $donor): array
    {
        return array_filter([
            'email' => $donor['email'] ?? null,
            'name' => $donor['name'] ?? null,
            'phone' => isset($donor['phone']) ? preg_replace('/\D/', '', $donor['phone']) : null,
            'description' => "Donor to {$this->organization->name}",
        ]);
    }

    private function portal(): string
    {
        return $this->organization->payarc_sandbox ? GatewayClient::SANDBOX_PORTAL : GatewayClient::LIVE_PORTAL;
    }

    /**
     * Sends the library's requests through Laravel's HTTP client, so tests can fake PayArc with Http::fake().
     *
     * @param  list<string>  $headers
     * @return array{status: int, body: string}
     */
    private function transport(string $method, string $url, array $headers, ?string $body): array
    {
        $headerMap = [];

        foreach ($headers as $header) {
            [$name, $value] = array_map('trim', explode(':', $header, 2)) + [1 => ''];
            $headerMap[$name] = $value;
        }

        try {
            $request = Http::withHeaders($headerMap)->timeout(45)->connectTimeout(10);

            if ($body !== null) {
                $request = $request->withBody($body, $headerMap['Content-Type'] ?? 'application/json');
            }

            $response = $request->send($method, $url);
        } catch (ConnectionException) {
            return ['status' => 0, 'body' => ''];
        }

        return ['status' => $response->status(), 'body' => $response->body()];
    }
}
