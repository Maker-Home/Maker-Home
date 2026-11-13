<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of sending notifications (docs/design.md NTF-7, SEC-14, OPS-16, R80): how many
 * notifications a person may switch off are sent to one person in one day, and how many messages of any
 * kind go to one email address that is not known to be the person's in one day, each counted from
 * midnight UTC. Notices a person may not switch off are never capped at an address known to be theirs.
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

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::OPTIONAL_PER_DAY, SettingType::Integer, self::DEFAULT_OPTIONAL_PER_DAY),
            new SettingDeclaration(self::UNCONFIRMED_PER_DAY, SettingType::Integer, self::DEFAULT_UNCONFIRMED_PER_DAY),
        ];
    }
}
