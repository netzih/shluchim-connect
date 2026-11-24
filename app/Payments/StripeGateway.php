<?php

namespace App\Payments;

use App\Models\Organization;
use App\Models\SavedCard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Stripe's REST API with the organization's own keys. The donate page creates a PaymentMethod with
 * Stripe.js; the server confirms a PaymentIntent with it. Cards that need extra verification (3-D Secure)
 * are declined with a message rather than handled, since the page has no redirect step.
 */
class StripeGateway implements PaymentGateway
{
    public const KEY = 'stripe';

    private const API = 'https://api.stripe.com/v1';

    public function __construct(private Organization $organization) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function name(): string
    {
        return 'Stripe';
    }

    public function verifyCredentials(): void
    {
        $response = $this->http()->get(self::API.'/balance');

        if (! $response->successful()) {
            throw new RuntimeException($response->json('error.message') ?? 'Stripe did not accept the secret key.');
        }

        if (! str_starts_with((string) $this->organization->stripe_publishable_key, 'pk_')) {
            throw new RuntimeException('The publishable key should start with pk_.');
        }

        $secretMode = str_starts_with((string) $this->organization->stripe_secret_key, 'sk_test_') || str_starts_with((string) $this->organization->stripe_secret_key, 'rk_test_');

        if ($secretMode !== str_starts_with((string) $this->organization->stripe_publishable_key, 'pk_test_')) {
            throw new RuntimeException('The secret and publishable keys must both be test keys or both be live keys.');
        }
    }

    /**
     * Apple Pay and Google Pay on the donate page need this site's domain registered on the organization's
     * Stripe account. Registering an already registered domain is harmless.
     */
    public function registerWalletDomain(string $domain): void
    {
        $response = $this->http()->asForm()->post(self::API.'/payment_method_domains', ['domain_name' => $domain]);

        if (! $response->successful() && $response->json('error.code') !== 'resource_already_exists') {
            throw new RuntimeException($response->json('error.message') ?? 'Stripe did not register the domain.');
        }
    }

    public function browserConfig(): array
    {
        return [
            'processor' => self::KEY,
            'public_key' => (string) $this->organization->stripe_publishable_key,
            'script_url' => 'https://js.stripe.com/v3/',
        ];
    }

    public function chargeToken(string $token, int $amountCents, string $reference, array $donor, string $description): ChargeResult
    {
        return $this->confirmIntent($reference, [
            'payment_method' => $token,
            ...$this->intentFields($amountCents, $reference, $description),
        ]);
    }

    public function saveAndCharge(string $token, int $amountCents, string $reference, array $donor, string $description): ChargeResult
    {
        try {
            $customer = $this->createCustomer($reference, $donor);
        } catch (ConnectionException $exception) {
            return ChargeResult::unknown($exception->getMessage());
        }

        if (! $customer->successful()) {
            return $this->failure($customer);
        }

        $result = $this->confirmIntent($reference, [
            'payment_method' => $token,
            'customer' => $customer->json('id'),
            'setup_future_usage' => 'off_session',
            ...$this->intentFields($amountCents, $reference, $description),
        ]);

        if (! $result->succeeded()) {
            return $result;
        }

        return new ChargeResult(
            status: $result->status,
            chargeId: $result->chargeId,
            brand: $result->brand,
            last4: $result->last4,
            savedCard: [
                'reference' => $customer->json('id').':'.$token,
                'brand' => $result->brand,
                'last4' => $result->last4,
                'exp_month' => $result->expMonth,
                'exp_year' => $result->expYear,
            ],
        );
    }

    /**
     * A customer plus a confirmed SetupIntent, which attaches the card for off-session charges.
     */
    public function saveCard(string $token, string $reference, array $donor): ChargeResult
    {
        try {
            $customer = $this->createCustomer($reference, $donor);

            if (! $customer->successful()) {
                return $this->failure($customer);
            }

            $setup = $this->http()
                ->withHeaders(['Idempotency-Key' => "{$reference}-setup"])
                ->asForm()
                ->post(self::API.'/setup_intents', [
                    'customer' => $customer->json('id'),
                    'payment_method' => $token,
                    'payment_method_types' => ['card'],
                    'usage' => 'off_session',
                    'confirm' => 'true',
                    'expand' => ['payment_method'],
                ]);
        } catch (ConnectionException $exception) {
            return ChargeResult::unknown($exception->getMessage());
        }

        if (! $setup->successful()) {
            return $this->failure($setup);
        }

        if ($setup->json('status') !== 'succeeded') {
            return new ChargeResult(ChargeResult::DECLINED, donorMessage: 'Your bank asked for extra verification that this form cannot do. Please try another card.', gatewayMessage: 'SetupIntent status '.$setup->json('status'));
        }

        $card = $setup->json('payment_method.card') ?? [];
        $brand = isset($card['brand']) ? ($card['brand'] === 'amex' ? 'Amex' : ucfirst($card['brand'])) : null;

        return new ChargeResult(ChargeResult::SUCCEEDED, brand: $brand, last4: $card['last4'] ?? null, savedCard: [
            'reference' => $customer->json('id').':'.$token,
            'brand' => $brand,
            'last4' => $card['last4'] ?? null,
            'exp_month' => isset($card['exp_month']) ? str_pad((string) $card['exp_month'], 2, '0', STR_PAD_LEFT) : null,
            'exp_year' => isset($card['exp_year']) ? (string) $card['exp_year'] : null,
        ]);
    }

    public function chargeSavedCard(SavedCard $card, int $amountCents, string $reference, string $description): ChargeResult
    {
        [$customerId, $paymentMethodId] = explode(':', $card->reference, 2) + [1 => ''];

        return $this->confirmIntent($reference, [
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'off_session' => 'true',
            ...$this->intentFields($amountCents, $reference, $description),
        ]);
    }

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $donor
     */
    private function createCustomer(string $reference, array $donor): Response
    {
        return $this->http()
            ->withHeaders(['Idempotency-Key' => "{$reference}-customer"])
            ->asForm()
            ->post(self::API.'/customers', array_filter([
                'email' => $donor['email'] ?? null,
                'name' => $donor['name'] ?? null,
                'phone' => $donor['phone'] ?? null,
                'description' => "Donor to {$this->organization->name}",
            ]));
    }

    /**
     * @return array<string, mixed>
     */
    private function intentFields(int $amountCents, string $reference, string $description): array
    {
        return [
            'amount' => $amountCents,
            'currency' => 'usd',
            'confirm' => 'true',
            'payment_method_types' => ['card'],
            'error_on_requires_action' => 'true',
            'description' => mb_substr($description, 0, 255),
            'metadata' => ['reference' => $reference, 'organization' => $this->organization->slug, 'software' => 'shluchim-connect'],
            'expand' => ['payment_method'],
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function confirmIntent(string $reference, array $fields): ChargeResult
    {
        try {
            $response = $this->http()
                ->withHeaders(['Idempotency-Key' => $reference])
                ->asForm()
                ->post(self::API.'/payment_intents', $fields);
        } catch (ConnectionException $exception) {
            return ChargeResult::unknown($exception->getMessage());
        }

        if (! $response->successful()) {
            return $this->failure($response);
        }

        $card = $response->json('payment_method.card') ?? [];

        if ($response->json('status') !== 'succeeded') {
            return ChargeResult::unknown('Stripe returned PaymentIntent status '.$response->json('status').'.');
        }

        return new ChargeResult(
            status: ChargeResult::SUCCEEDED,
            chargeId: $response->json('id'),
            brand: isset($card['brand']) ? ucfirst($card['brand'] === 'amex' ? 'Amex' : $card['brand']) : null,
            last4: $card['last4'] ?? null,
            expMonth: isset($card['exp_month']) ? str_pad((string) $card['exp_month'], 2, '0', STR_PAD_LEFT) : null,
            expYear: isset($card['exp_year']) ? (string) $card['exp_year'] : null,
        );
    }

    /**
     * Card errors (HTTP 402) are declines with wording Stripe writes for the cardholder. Server errors and
     * rate limits are ambiguous, since the charge may have gone through.
     */
    private function failure(Response $response): ChargeResult
    {
        $error = $response->json('error') ?? [];

        if ($response->serverError() || $response->status() === 429 || $response->status() === 409) {
            return ChargeResult::unknown($error['message'] ?? "Stripe returned HTTP {$response->status()}.");
        }

        $donorMessage = match ($error['code'] ?? null) {
            'authentication_required' => 'Your bank asked for extra verification that this form cannot do. Please try another card.',
            'card_declined', 'expired_card', 'incorrect_cvc', 'incorrect_number', 'processing_error', 'incorrect_zip' => $error['message'] ?? 'Your card was declined.',
            default => ($error['type'] ?? null) === 'card_error'
                ? ($error['message'] ?? 'Your card was declined.')
                : 'The payment could not be processed, so no charge was made. Please contact us.',
        };

        return new ChargeResult(ChargeResult::DECLINED, donorMessage: $donorMessage, gatewayMessage: $error['message'] ?? "Stripe returned HTTP {$response->status()}.");
    }

    private function http(): PendingRequest
    {
        return Http::withBasicAuth((string) $this->organization->stripe_secret_key, '')
            ->withHeaders(['Stripe-Version' => '2024-06-20'])
            ->timeout(45)
            ->connectTimeout(10);
    }
}
