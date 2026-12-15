<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Channel;
use App\ApiClient\NotificationGroup;
use App\Support\Admin\IntegrationWords;
use App\Support\Admin\Words;

/**
 * The words the member's notification pages use (docs/design.md NTF-3, POR-9): a notification named in
 * words from its key, as the admin's notification pages name it, since the API gives a person's choice
 * no name of its own, without the key's first word where the group it stands in already says it; the
 * groups' titles and the line under each; and the channels a notification goes on, in the order they are
 * tried, a chat direct message named by the chat service that carries it, as its plugin names itself
 * (the organization's `chatTransportName`), and in words of the frontend's own while none is on.
 */
final class NoticeWords
{
    /**
     * A notification's name: its key's dotted parts in words, each but the first in small letters, so
     * `security.passwordChanged` reads "Security: password changed". The key itself is never shown.
     *
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public static function name(string $notificationKey, ?NotificationGroup $group = null): string
    {
        $parts = explode('.', $notificationKey);
        if (count($parts) > 1 && $group !== null && in_array($parts[0], self::wordsOfGroup($group), true)) {
            array_shift($parts);
        }

        return ucfirst(implode(': ', array_map(
            static fn (string $part): string => mb_strtolower(Words::of($part)),
            $parts,
        )));
    }

    /**
     * A group's title: "Classes and events".
     *
     * @param  NotificationGroup  $group  The group.
     */
    public static function groupTitle(NotificationGroup $group): string
    {
        return match ($group) {
            NotificationGroup::ClassesAndEvents => 'Classes and events',
            NotificationGroup::BillingAndAccount => 'Billing and account',
            NotificationGroup::Security => 'Security',
            NotificationGroup::Roles => 'Your roles',
        };
    }

    /**
     * The line under a group's title, which says what is in it.
     *
     * @param  NotificationGroup  $group  The group.
     */
    public static function groupLine(NotificationGroup $group): string
    {
        return match ($group) {
            NotificationGroup::ClassesAndEvents => 'Your registrations, waitlists, session passes, signatures, reviews and no-shows, messages with instructors, teaching, and your certifications.',
            NotificationGroup::BillingAndAccount => 'Payments, cards, invoices and refunds, your membership and household, agreements, items you rent, and messages from the staff.',
            NotificationGroup::Security => 'Sign-in links and codes you asked for, a new device, a changed password, sign-in address or second factor, your roles, and your access card.',
            NotificationGroup::Roles => 'Notices to a role you hold: classes scheduled, moved or canceled, offers to teach, and the board\'s and admins\' notices.',
        };
    }

    /**
     * A channel in words: "Email", "Text message", or the chat service's name and "direct message".
     *
     * @param  Channel|string  $channel  The channel, or a value this frontend does not know.
     * @param  ?string  $chat  The name the chat service a direct message goes by gives itself; null while none is on.
     */
    public static function channel(Channel|string $channel, ?string $chat = null): string
    {
        if ($channel === Channel::ChatDirectMessage && $chat !== null && trim($chat) !== '') {
            return trim($chat).' direct message';
        }

        return is_string($channel) ? Words::of($channel) : IntegrationWords::channel($channel);
    }

    /**
     * The channels chosen, in the order they are tried: "Email, then text message"; "Off" for none.
     *
     * @param  list<Channel|string>  $channels  The channels, in their order.
     * @param  ?string  $chat  The name the chat service a direct message goes by gives itself; null while none is on.
     */
    public static function chosen(array $channels, ?string $chat = null): string
    {
        if ($channels === []) {
            return 'Off';
        }
        $first = self::channel(array_shift($channels), $chat);
        // A channel the chat service names keeps the service's own name as it writes it.
        $rest = array_map(static fn (Channel|string $channel): string => $channel === Channel::ChatDirectMessage && $chat !== null && trim($chat) !== '' ? self::channel($channel, $chat) : mb_strtolower(self::channel($channel)), $channels);

        return $rest === [] ? $first : $first.', then '.implode(', then ', $rest);
    }

    /**
     * The sentence that says a choice was saved: "Security: password changed now goes by email, then
     * text message." or "Events: reminder is now off."
     *
     * @param  string  $notificationKey  The notification's key.
     * @param  list<Channel|string>  $channels  The channels it goes on now, in their order; none when it is off.
     */
    public static function saved(string $notificationKey, array $channels): string
    {
        $name = self::name($notificationKey);

        return $channels === [] ? $name.' is now off.' : $name.' now goes by '.mb_strtolower(self::chosen($channels)).'.';
    }

    /**
     * The first words of a key that its group's title already says, so a name in the group leaves them out.
     *
     * @param  NotificationGroup  $group  The group.
     * @return list<string>
     */
    private static function wordsOfGroup(NotificationGroup $group): array
    {
        return match ($group) {
            NotificationGroup::ClassesAndEvents => ['events'],
            NotificationGroup::BillingAndAccount => ['billing'],
            NotificationGroup::Security => ['security'],
            NotificationGroup::Roles => [],
        };
    }

    /**
     * The channel's value, for a form's box.
     *
     * @param  Channel|string  $channel  The channel.
     */
    public static function value(Channel|string $channel): string
    {
        return is_string($channel) ? $channel : $channel->value;
    }
}
