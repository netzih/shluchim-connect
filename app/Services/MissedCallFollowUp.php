<?php

namespace App\Services;

use App\Jobs\SendAutomatedText;
use App\Models\Call;
use App\Models\Conversation;
use App\Support\PhoneNumber;

/**
 * Texts a caller nobody spoke to, so they can reply instead of calling again. At most once a day per caller;
 * on Shabbos and Yom Tov the text waits until after havdalah (see SendAutomatedText).
 */
class MissedCallFollowUp
{
    public const AUTOMATION = 'missed_call';

    public const ONCE_PER_HOURS = 24;

    public function handle(Call $call): void
    {
        $organization = $call->organization;
        $phone = PhoneNumber::toE164($call->from);

        if (! $organization->textsBackMissedCalls()
            || $call->direction !== 'inbound'
            || $call->accepted
            || $call->outcome === 'answered'
            || ! PhoneNumber::isCallable($phone)) {
            return;
        }

        $conversation = Conversation::forPhone($organization, $phone);

        if ($conversation->isOptedOut() || $this->recentlyTextedBack($call, $phone)) {
            return;
        }

        // Claim the call so a repeated status webhook can't send a second text.
        if (Call::whereKey($call->getKey())->whereNull('texted_back_at')->update(['texted_back_at' => now()]) === 0) {
            return;
        }

        SendAutomatedText::dispatch($conversation, $organization->missedCallText(), self::AUTOMATION);
    }

    private function recentlyTextedBack(Call $call, string $phone): bool
    {
        return Call::query()
            ->where('organization_id', $call->organization_id)
            ->whereKeyNot($call->getKey())
            ->whereIn('from', array_unique([$phone, $call->from]))
            ->where('texted_back_at', '>=', now()->subHours(self::ONCE_PER_HOURS))
            ->exists();
    }
}
