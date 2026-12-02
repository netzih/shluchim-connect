<?php

namespace App\Services;

use App\Jobs\SendAutomatedText;
use App\Models\Announcement;
use App\Models\Conversation;
use App\Models\Organization;
use App\Models\User;
use RuntimeException;

/**
 * The opt-in announcements list: people join by texting JOIN, leave with STOP, and get texts the team sends to everyone.
 */
class Announcements
{
    public const AUTOMATION = 'announcement';

    public const JOIN_KEYWORD = 'JOIN';

    public function isJoinRequest(Organization $organization, Conversation $conversation, string $body): bool
    {
        return strtoupper(trim($body)) === self::JOIN_KEYWORD
            && $organization->sendsAnnouncements()
            && ! $conversation->isOptedOut();
    }

    /**
     * Adds the person to the list and confirms it by text, with the disclosures carriers require.
     */
    public function subscribe(Conversation $conversation): void
    {
        $organization = $conversation->organization;
        $alreadySubscribed = $conversation->subscribed_at !== null;

        if (! $alreadySubscribed) {
            $conversation->forceFill(['subscribed_at' => now()])->save();
        }

        SendAutomatedText::dispatch(
            $conversation,
            "{$organization->name}: ".($alreadySubscribed ? 'You’re already signed up for announcements.' : 'You’re signed up for announcements.')
                .' Msg frequency varies. Msg&data rates may apply. Reply HELP for help, STOP to opt out.',
            'announcement_join',
        );
    }

    /**
     * Queues the announcement to everyone on the list. Each text waits out Shabbos and Yom Tov on its own.
     */
    public function send(Organization $organization, User $sender, string $body): Announcement
    {
        if (! $organization->sendsAnnouncements()) {
            throw new RuntimeException('Announcements are turned off for this organization.');
        }

        $recipients = $organization->announcementSubscribers()->get();
        $text = Announcement::textFor($organization, $body);

        $announcement = $organization->announcements()->create([
            'user_id' => $sender->id,
            'body' => trim($body),
            'recipients_count' => $recipients->count(),
        ]);

        foreach ($recipients as $conversation) {
            SendAutomatedText::dispatch($conversation, $text, self::AUTOMATION);
        }

        return $announcement;
    }
}
