<?php

namespace App\Services;

use App\Jobs\FollowUpDonation;
use App\Models\Conversation;
use App\Models\Donation;
use App\Models\Organization;
use App\Models\SavedCard;
use App\Payments\CacheVelocityStore;
use App\Payments\ChargeResult;
use App\Payments\PaymentGateway;
use App\Payments\PaymentManager;
use Illuminate\Support\Facades\Log;
use Payarc\VelocityGuard;
use RuntimeException;

/**
 * Takes a gift: records it before charging (so a lost answer can be traced by its reference), charges the
 * token or saved card, saves the card when asked, and hands successful gifts to FollowUpDonation for the
 * thank-you, receipt and CRM.
 */
class Donations
{
    public const MIN_CENTS = 100;

    public const MAX_CENTS = 2_500_000;

    /**
     * @param  array{name: ?string, email: ?string, phone?: ?string}  $donor
     */
    public function chargeToken(
        Organization $organization,
        ?Conversation $conversation,
        string $token,
        int $amountCents,
        array $donor,
        bool $saveCard,
        ?string $dedication = null,
        ?string $ip = null,
    ): Donation {
        $gateway = $this->gateway($organization);
        $guard = $this->guard($organization);

        if ($ip !== null && $guard->check($ip) !== null) {
            throw new RuntimeException('Card payments are paused for a few minutes. Please try again later.');
        }

        $donation = $organization->donations()->create([
            'conversation_id' => $conversation?->id,
            'source' => 'web',
            'processor' => $gateway->key(),
            'amount_cents' => $amountCents,
            'donor_name' => $donor['name'] ?? null,
            'donor_email' => $donor['email'] ?? null,
            'donor_phone' => $donor['phone'] ?? $conversation?->phone,
            'dedication' => $dedication,
        ]);

        $description = $this->description($organization, $dedication);
        $result = $saveCard && $conversation && filled($donor['email'] ?? null)
            ? $gateway->saveAndCharge($token, $amountCents, $donation->reference, $donor, $description)
            : $gateway->chargeToken($token, $amountCents, $donation->reference, $donor, $description);

        if ($result->status === ChargeResult::DECLINED && $ip !== null && $guard->recordFailure($ip) === VelocityGuard::TRIPPED) {
            Log::warning('Card payments paused after repeated declines', ['organization' => $organization->id]);
        }

        if (isset($result->savedCard['reference']) && $conversation && $result->succeeded()) {
            $this->rememberCard($organization, $conversation, $gateway, $result, $donor);
        }

        return $this->finish($donation, $result);
    }

    public function chargeSavedCard(SavedCard $card, int $amountCents, string $source = 'text'): Donation
    {
        $organization = $card->organization;
        $gateway = $this->gateway($organization);

        if ($gateway->key() !== $card->processor) {
            throw new RuntimeException('This card was saved with a different payment processor.');
        }

        $donation = $organization->donations()->create([
            'conversation_id' => $card->conversation_id,
            'source' => $source,
            'processor' => $gateway->key(),
            'amount_cents' => $amountCents,
            'donor_name' => $card->name,
            'donor_email' => $card->email,
            'donor_phone' => $card->conversation?->phone,
        ]);

        return $this->finish($donation, $gateway->chargeSavedCard($card, $amountCents, $donation->reference, $this->description($organization, null)));
    }

    /**
     * A gift taken during a call by the phone provider's Pay Connector, which charged the card itself.
     */
    public function recordPhoneGift(Organization $organization, ?Conversation $conversation, ?int $callId, int $amountCents, string $chargeId, ?string $brand, ?string $last4): Donation
    {
        $donation = $organization->donations()->firstOrCreate(
            ['organization_id' => $organization->id, 'charge_id' => $chargeId],
            [
                'conversation_id' => $conversation?->id,
                'call_id' => $callId,
                'source' => 'phone',
                'processor' => 'twilio-pay:'.$organization->phone_pay_connector,
                'amount_cents' => $amountCents,
                'status' => 'succeeded',
                'card_brand' => $brand,
                'card_last4' => $last4,
                'donor_name' => $conversation?->contact_name,
                'donor_phone' => $conversation?->phone,
            ],
        );

        if ($donation->wasRecentlyCreated) {
            FollowUpDonation::dispatch($donation);
        }

        return $donation;
    }

    private function finish(Donation $donation, ChargeResult $result): Donation
    {
        $donation->update([
            'status' => $result->status,
            'charge_id' => $result->chargeId,
            'card_brand' => $result->brand,
            'card_last4' => $result->last4,
            'failure_message' => $result->succeeded() ? null : mb_substr((string) $result->gatewayMessage, 0, 255),
        ]);

        if ($result->status === ChargeResult::UNKNOWN) {
            Log::warning('Donation charge had no reliable answer; check the processor before retrying', ['donation' => $donation->id, 'reference' => $donation->reference]);
        }

        if ($result->succeeded()) {
            FollowUpDonation::dispatch($donation);
        }

        $donation->donorMessage = $result->donorMessage;

        return $donation;
    }

    /**
     * @param  array{name: ?string, email: ?string}  $donor
     */
    private function rememberCard(Organization $organization, Conversation $conversation, PaymentGateway $gateway, ChargeResult $result, array $donor): void
    {
        SavedCard::updateOrCreate(
            ['conversation_id' => $conversation->id, 'processor' => $gateway->key()],
            [
                'organization_id' => $organization->id,
                'reference' => $result->savedCard['reference'],
                'brand' => $result->savedCard['brand'] ?? $result->brand,
                'last4' => $result->savedCard['last4'] ?? $result->last4,
                'exp_month' => $result->savedCard['exp_month'] ?? null,
                'exp_year' => $result->savedCard['exp_year'] ?? null,
                'email' => $donor['email'] ?? null,
                'name' => $donor['name'] ?? null,
            ],
        );
    }

    private function gateway(Organization $organization): PaymentGateway
    {
        $gateway = PaymentManager::for($organization);

        if (! $gateway || ! $organization->donations_enabled) {
            throw new RuntimeException("{$organization->name} isn't taking donations online right now.");
        }

        return $gateway;
    }

    private function guard(Organization $organization): VelocityGuard
    {
        return new VelocityGuard(new CacheVelocityStore("donations:velocity:{$organization->id}:"));
    }

    private function description(Organization $organization, ?string $dedication): string
    {
        return "Donation to {$organization->name}".($dedication ? " ({$dedication})" : '');
    }
}
