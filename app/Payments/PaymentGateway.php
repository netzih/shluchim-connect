<?php

namespace App\Payments;

use App\Models\SavedCard;

/**
 * One organization's payment processor. Card numbers never reach this app: the browser turns them into a
 * single-use token (PayArc Hosted Fields or Stripe Elements), and these methods charge or save that token.
 */
interface PaymentGateway
{
    public function key(): string;

    public function name(): string;

    /**
     * Checks the credentials without charging anything. Throws when the processor refuses them.
     */
    public function verifyCredentials(): void;

    /**
     * What the donate page needs to show the card fields.
     *
     * @return array{processor: string, public_key: string, script_url: string}
     */
    public function browserConfig(): array;

    /**
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $donor
     */
    public function chargeToken(string $token, int $amountCents, string $reference, array $donor, string $description): ChargeResult;

    /**
     * Saves the card for later gifts, then charges it. The result's savedCard is set when the card was saved.
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $donor
     */
    public function saveAndCharge(string $token, int $amountCents, string $reference, array $donor, string $description): ChargeResult;

    public function chargeSavedCard(SavedCard $card, int $amountCents, string $reference, string $description): ChargeResult;

    /**
     * Saves a card without charging it (a donor replacing the card on a monthly gift). The result has no
     * charge; its savedCard is set when the card was saved.
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $donor
     */
    public function saveCard(string $token, string $reference, array $donor): ChargeResult;
}
