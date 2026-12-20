<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\NotificationGroup;
use App\Enums\SettingType;
use App\Support\PublicId;
use App\Support\SettingDeclaration;

/**
 * The settings of sending notifications (docs/design.md NTF-7, SEC-14, OPS-16, R80): how many
 * notifications a person may switch off are sent to one person in one day, and how many messages of any
 * type go to one email address that is not known to be the person's in one day, each counted from
 * midnight UTC. Notices a person may not switch off are never capped at an address known to be theirs.
 * And which message transport sends email, where more than one carries it (INT-13): the plugin's id,
 * or empty for the first that carries email in name order, which is the one there is. And whether each
 * group of notifications is sent at all (NTF-1, MIG-42): one switch for each group, for the whole
 * organization, off until an admin turns it on, so nothing is sent while the system the move leaves still
 * carries that part of the business.
 */
final readonly class NotificationSettings
{
    /** The most optional notifications one person is sent in a day. */
    public const string OPTIONAL_PER_DAY = 'notificationOptionalPerDay';

    /** Its default. */
    public const int DEFAULT_OPTIONAL_PER_DAY = 10;

    /** The most messages one email address nobody confirmed is sent in a day, whatever the notice. */
    public const string UNCONFIRMED_PER_DAY = 'notificationUnconfirmedAddressPerDay';

    /** Its default. */
    public const int DEFAULT_UNCONFIRMED_PER_DAY = 10;

    /** The id of the message transport that sends email; empty for the first that carries it. */
    public const string EMAIL_TRANSPORT = 'notificationEmailTransport';

    /** Its default: no choice made. */
    public const string DEFAULT_EMAIL_TRANSPORT = '';

    /** The first part of the key of each group's switch, which the group's case name follows. */
    public const string GROUP_ON_PREFIX = 'notificationsOn';

    /**
     * The declarations: the limits, the email transport, and one switch for each group, off.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::OPTIONAL_PER_DAY, SettingType::Integer, self::DEFAULT_OPTIONAL_PER_DAY),
            new SettingDeclaration(self::UNCONFIRMED_PER_DAY, SettingType::Integer, self::DEFAULT_UNCONFIRMED_PER_DAY),
            new SettingDeclaration(self::EMAIL_TRANSPORT, SettingType::Text, self::DEFAULT_EMAIL_TRANSPORT),
            ...array_map(
                static fn (NotificationGroup $group): SettingDeclaration => new SettingDeclaration(self::groupOnKey($group), SettingType::Boolean, false),
                NotificationGroup::cases(),
            ),
        ];
    }

    /**
     * The key of the setting that turns a group of notifications on for the whole organization:
     * `notificationsOnBillingAndAccount` for the group Billing and account.
     *
     * @param  NotificationGroup  $group  The group.
     */
    public static function groupOnKey(NotificationGroup $group): string
    {
        return self::GROUP_ON_PREFIX.$group->name;
    }

    /**
     * What is wrong with a value of the email transport's setting, or null: it is empty or a plugin's id.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function emailTransportProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && ($value === '' || PublicId::fromText($value) instanceof PublicId)
            ? null : 'This is a message transport\'s id, or empty for the one that carries email.';
    }
}
