<?php

declare(strict_types=1);

namespace App\Enums\Notifications;

/**
 * How a notification stands for the whole organization (docs/design.md NTF-1, MIG-42), as the catalogue's list
 * is filtered by it.
 */
enum NotificationStatus: string
{
    /** It has a switch, and the switch is on. */
    case On = 'on';

    /** It has a switch, and the switch is off. */
    case Off = 'off';

    /** It is always enabled and has no switch. */
    case Always = 'always';

    /**
     * How a notification stands.
     *
     * @param  bool  $alwaysEnabled  Whether it is always enabled.
     * @param  bool  $enabled  Whether it is sent, as the switches answer it.
     */
    public static function of(bool $alwaysEnabled, bool $enabled): self
    {
        if ($alwaysEnabled) {
            return self::Always;
        }

        return $enabled ? self::On : self::Off;
    }
}
