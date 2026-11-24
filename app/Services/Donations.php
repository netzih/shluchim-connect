<?php

namespace App\Services;

use App\Jobs\FollowUpDonation;
use App\Jobs\MonthlyGiftDeclined;
use App\Models\Conversation;
use App\Models\Donation;
use App\Models\Organization;
use App\Models\RecurringGift;
use App\Models\SavedCard;
use App\Payments\CacheVelocityStore;
use App\Payments\ChargeResult;
use App\Payments\PaymentGateway;
use App\Payments\PaymentManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        bool $monthly = false,
    ): Donation {
        $gateway = $this->gateway($organization);
        $guard = $this->guard($organization);

        if ($monthly && blank($donor['email'] ?? null)) {
            throw new RuntimeException('An email address is needed for a monthly gift.');
        }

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
        $result = $monthly || ($saveCard && $conversation && filled($donor['email'] ?? null))
            ? $gateway->saveAndCharge($token, $amountCents, $donation->reference, $donor, $description)
            : $gateway->chargeToken($token, $amountCents, $donation->reference, $donor, $description);

        if ($result->status === ChargeResult::DECLINED && $ip !== null && $guard->recordFailure($ip) === VelocityGuard::TRIPPED) {
            Log::warning('Card payments paused after repeated declines', ['organization' => $organization->id]);
        }

        $card = isset($result->savedCard['reference']) && $result->succeeded() && ($conversation || $monthly)
            ? $this->rememberCard($organization, $conversation, $gateway, $result, $donor)
            : null;

        if ($monthly && $result->succeeded()) {
            $this->startMonthly($donation, $card);
        }

        return $this->finish($donation, $result);
    }

    /**
     * Charges one month of a monthly gift. The next date is moved on before charging, so two overlapping
     * runs can never charge the same month twice. Declines are retried RETRY_DAYS apart, then the gift pauses.
     */
    public function chargeMonthly(RecurringGift $gift): ?Donation
    {
        $due = $gift->next_charge_on->toDateString();
        $today = now($gift->organization->timezone)->startOfDay();
        $next = $gift->nextMonthlyDate($today);

        $claimed = RecurringGift::whereKey($gift->getKey())
            ->where('status', 'active')
            ->whereDate('next_charge_on', $due)
            ->update(['next_charge_on' => $next->toDateString()]);

        if ($claimed === 0) {
            return null;
        }

        $gift->refresh();
        $card = $gift->savedCard;

        if (! $card) {
            $gift->update(['status' => 'paused']);

            return null;
        }

        try {
            $donation = $this->chargeSavedCard($card, $gift->amount_cents, 'monthly', $gift);
        } catch (RuntimeException $exception) {
            // Donations were turned off or the processor changed: hold the gift rather than skip months silently.
            $gift->update(['status' => 'paused']);
            Log::warning('Monthly gift paused', ['gift' => $gift->id, 'reason' => $exception->getMessage()]);

            return null;
        }

        if ($donation->succeeded()) {
            $gift->update(['failed_attempts' => 0, 'last_charged_at' => now()]);
        } elseif ($donation->status === 'declined') {
            $attempts = $gift->failed_attempts + 1;
            $gift->update($attempts >= RecurringGift::MAX_FAILED_ATTEMPTS
                ? ['failed_attempts' => $attempts, 'status' => 'paused']
                : ['failed_attempts' => $attempts, 'next_charge_on' => $today->addDays(RecurringGift::RETRY_DAYS)->toDateString()]);
            MonthlyGiftDeclined::dispatch($gift, $donation);
        }

        return $donation;
    }

    /**
     * Puts a new card on a monthly gift. A paused gift starts again and is charged on the next run.
     */
    public function replaceMonthlyCard(RecurringGift $gift, string $token): ChargeResult
    {
        $organization = $gift->organization;
        $gateway = $this->gateway($organization);
        $result = $gateway->saveCard($token, (string) Str::uuid(), ['name' => $gift->donor_name, 'email' => $gift->donor_email, 'phone' => $gift->conversation?->phone]);

        if (! isset($result->savedCard['reference']) || ! $result->succeeded()) {
            return $result;
        }

        $card = $this->rememberCard($organization, $gift->conversation, $gateway, $result, ['name' => $gift->donor_name, 'email' => $gift->donor_email]);
        $gift->update([
            'saved_card_id' => $card->id,
            'failed_attempts' => 0,
            ...($gift->status === 'paused' ? ['status' => 'active', 'next_charge_on' => now($organization->timezone)->toDateString()] : []),
        ]);

        return $result;
    }

    private function startMonthly(Donation $donation, ?SavedCard $card): void
    {
        $organization = $donation->organization;
        $today = now($organization->timezone);
        $gift = $organization->recurringGifts()->make([
            'conversation_id' => $donation->conversation_id,
            'saved_card_id' => $card?->id,
            'amount_cents' => $donation->amount_cents,
            'day_of_month' => min($today->day, 28),
            'donor_name' => $donation->donor_name,
            'donor_email' => $donation->donor_email,
            'dedication' => $donation->dedication,
            'last_charged_at' => now(),
        ]);
        $gift->next_charge_on = $gift->nextMonthlyDate($today);
        $gift->save();

        $donation->update(['recurring_gift_id' => $gift->id]);
    }

    public function chargeSavedCard(SavedCard $card, int $amountCents, string $source = 'text', ?RecurringGift $gift = null): Donation
    {
        $organization = $card->organization;
        $gateway = $this->gateway($organization);

        if ($gateway->key() !== $card->processor) {
            throw new RuntimeException('This card was saved with a different payment processor.');
        }

        $donation = $organization->donations()->create([
            'conversation_id' => $gift?->conversation_id ?? $card->conversation_id,
            'recurring_gift_id' => $gift?->id,
            'source' => $source,
            'processor' => $gateway->key(),
            'amount_cents' => $amountCents,
            'donor_name' => $gift?->donor_name ?? $card->name,
            'donor_email' => $gift?->donor_email ?? $card->email,
            'donor_phone' => $card->conversation?->phone,
            'dedication' => $gift?->dedication,
        ]);

        $description = $this->description($organization, $gift?->dedication).($gift ? ' (monthly)' : '');

        return $this->finish($donation, $gateway->chargeSavedCard($card, $amountCents, $donation->reference, $description));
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
     * Keeps one card per donor conversation (the newest). Monthly donors without a conversation get their own card row.
     *
     * @param  array{name: ?string, email: ?string}  $donor
     */
    private function rememberCard(Organization $organization, ?Conversation $conversation, PaymentGateway $gateway, ChargeResult $result, array $donor): SavedCard
    {
        $attributes = [
            'organization_id' => $organization->id,
            'reference' => $result->savedCard['reference'],
            'brand' => $result->savedCard['brand'] ?? $result->brand,
            'last4' => $result->savedCard['last4'] ?? $result->last4,
            'exp_month' => $result->savedCard['exp_month'] ?? null,
            'exp_year' => $result->savedCard['exp_year'] ?? null,
            'email' => $donor['email'] ?? null,
            'name' => $donor['name'] ?? null,
        ];

        if (! $conversation) {
            return SavedCard::create(['processor' => $gateway->key(), ...$attributes]);
        }

        return SavedCard::updateOrCreate(
            ['conversation_id' => $conversation->id, 'processor' => $gateway->key()],
            $attributes,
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
