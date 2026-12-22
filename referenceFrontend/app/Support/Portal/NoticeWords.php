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
 * no name of its own; the groups' titles and the line under each; and a channel in words, a chat direct
 * message named by the chat service that carries it, as its plugin names itself (the organization's
 * `chatTransportName`), and in words of the frontend's own while none is on.
 */
final class NoticeWords
{
    /**
     * A notification's name: its key's dotted parts in words, each but the first in small letters, so
     * `security.passwordChanged` reads "Security: password changed". The key itself is never shown.
     *
     * @param  string  $notificationKey  The notification's key in the catalogue.
     */
    public static function name(string $notificationKey): string
    {
        return ucfirst(implode(': ', array_map(
            static fn (string $part): string => mb_strtolower(Words::of($part)),
            explode('.', $notificationKey),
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
            NotificationGroup::Billing => 'Billing',
            NotificationGroup::MembershipAndAccount => 'Membership and account',
            NotificationGroup::ClassesAndEvents => 'Classes and events',
            NotificationGroup::Teaching => 'Teaching',
            NotificationGroup::Security => 'Security',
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
            NotificationGroup::Billing => 'Your cards, invoices, payments and refunds, your donations, a payment that failed, your renewal coming, and your reimbursement requests.',
            NotificationGroup::MembershipAndAccount => 'Your membership and household, invitations, agreements and signatures, items you rent and their waitlists, referrals, reports you asked for, and messages from the admins.',
            NotificationGroup::ClassesAndEvents => 'Your registrations, waitlists, session passes, signatures for a session, reviews and no-shows, messages from your instructors, and your certifications.',
            NotificationGroup::Teaching => 'Classes you teach: your offers to teach and instructor applications, your session requests and changes, a teacher needed, and messages from your students.',
            NotificationGroup::Security => 'Sign-in links and codes you asked for, a new device, a changed password, sign-in address or second factor, your roles, and your access card.',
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
}
