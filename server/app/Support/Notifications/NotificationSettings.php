<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of sending notifications (docs/design.md NTF-7, OPS-16): how many notifications a person
 * may switch off are sent to one person in one day, counted from midnight UTC. Notices a person may not
 * switch off are never capped.
 */
final readonly class NotificationSettings
{
    /** The most optional notifications one person is sent in a day. */
    public const string OPTIONAL_PER_DAY = 'notificationOptionalPerDay';

    /** Its default. */
    public const int DEFAULT_OPTIONAL_PER_DAY = 10;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::OPTIONAL_PER_DAY, SettingType::Integer, self::DEFAULT_OPTIONAL_PER_DAY)];
    }
}
