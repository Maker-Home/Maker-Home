<?php

declare(strict_types=1);

namespace App\Support\MailingLists;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\Timing;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The mailing lists part's notice (docs/design.md MSG-3, SEC-14): the email that asks the owner of an
 * address to confirm a sign-up to a list, with the link that does it.
 *
 * It goes to the address alone, which a stranger may have typed, so by email and nothing else, held to
 * the day's cap of an address nobody confirmed and to the do-not-send list, and it carries nothing a
 * stranger typed: the list's name is an admin's, and the address is not repeated in it. Its one secret is
 * the link. It is no link a person asked for on the sign-in pages, so a second one alike in every way that
 * day is not sent.
 */
final class MailingListNotices
{
    /** The email that asks an address's owner to confirm a sign-up. */
    public const string CONFIRM_SUBSCRIPTION = 'mailingLists.confirmSubscription';

    /** The made-up values a preview and a test are filled with. */
    private const array SAMPLES = [
        'organization' => 'Sample Organization',
        'list' => 'Sample newsletter',
        'days' => '7',
        'link' => 'https://members.example.org/lists/confirm?secret=sample',
    ];

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            new NotificationEntry(
                key: self::CONFIRM_SUBSCRIPTION,
                hook: null,
                receivers: null,
                audience: Audience::Person,
                group: NotificationGroup::MembershipAndAccount,
                channels: [Channel::Email],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Confirm your sign-up',
                    'Someone asked for this address to be sent {list} from {organization}. To confirm, open this link and press the button there: {link} It works within {days} days. If it was not you, you can ignore this message: nothing more is sent here unless it is confirmed.')],
                samples: self::SAMPLES,
                secretParameters: ['link'],
            ),
        ];
    }
}
