<?php

namespace App\Services;

use App\Jobs\ChargeTextGift;
use App\Jobs\SendAutomatedText;
use App\Models\Conversation;
use App\Models\Donation;

/**
 * Donating by text. "GIVE" (or "DONATE") gets a link to the donate page. "GIVE 36" from someone with a
 * saved card asks them to reply 1 to confirm (or 2 for a link instead); otherwise it sends a link with the
 * amount filled in. Replies "1" and "2" only count within a few minutes of that question. Every reply is an
 * automated text, so on Shabbos and Yom Tov it waits until after havdalah, and each ends with how to opt out,
 * as the texting registration promises.
 */
class TextToGive
{
    public const CONFIRM_MINUTES = 15;

    public const OPT_OUT_FOOTER = 'Reply STOP to opt out.';

    private const KEYWORD = '/^(?:GIVE|DONATE)(?:\s+\$?(\d{1,6}(?:\.\d{1,2})?))?$/i';

    /**
     * Returns true when the text was a donation keyword or answer and has been handled.
     */
    public function handle(Conversation $conversation, string $body): bool
    {
        $organization = $conversation->organization;
        $text = trim($body);

        if (! $organization->takesDonations() || ! $organization->sms_outbound_enabled || $conversation->isOptedOut()) {
            return false;
        }

        if ($this->awaitingAnswer($conversation) && in_array($text, ['1', '2'], true)) {
            $amountCents = $conversation->pending_gift_cents;
            $conversation->forceFill(['pending_gift_cents' => null, 'pending_gift_at' => null])->save();

            if ($text === '1') {
                ChargeTextGift::dispatch($conversation, $amountCents);
            } else {
                $this->reply($conversation, "Give to {$organization->name} with any card here: {$conversation->giveUrl($amountCents)}");
            }

            return true;
        }

        if (preg_match(self::KEYWORD, $text, $matches) !== 1) {
            return false;
        }

        $amountCents = isset($matches[1]) ? (int) round((float) $matches[1] * 100) : null;

        if ($amountCents !== null && ($amountCents < Donations::MIN_CENTS || $amountCents > Donations::MAX_CENTS)) {
            $amountCents = null;
        }

        $card = $amountCents ? $conversation->savedCardForCurrentProcessor() : null;

        if ($card && ! $card->isExpired()) {
            $conversation->forceFill(['pending_gift_cents' => $amountCents, 'pending_gift_at' => now()])->save();
            $this->reply($conversation, 'Reply 1 to give '.Donation::dollars($amountCents)." to {$organization->name} with your {$card->label()}, or 2 to use a different card.");

            return true;
        }

        $this->reply($conversation, "Thank you! Give to {$organization->name} here: {$conversation->giveUrl($amountCents)}");

        return true;
    }

    private function awaitingAnswer(Conversation $conversation): bool
    {
        return $conversation->pending_gift_cents !== null
            && $conversation->pending_gift_at?->greaterThan(now()->subMinutes(self::CONFIRM_MINUTES));
    }

    private function reply(Conversation $conversation, string $body): void
    {
        SendAutomatedText::dispatch($conversation, $body.' '.self::OPT_OUT_FOOTER, 'donation');
    }
}
