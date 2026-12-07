<?php

declare(strict_types=1);

namespace App\Support\BillingSwitch;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the billing switch (docs/design.md MIG-42, MIG-16): whether the hourly job writes the
 * import source's member roll, and whether the hourly job switches each ready membership on its own.
 */
final readonly class BillingSwitchSettings
{
    /**
     * Whether the old system's member roll is written. Turned on, each hour the system changes the old
     * system's record of each person it bills to match them here: it switches their membership on or off
     * there, and adds a person who joined here, with the key saved for writing. Off, it changes nothing
     * there and only shows, on each item of the list Out of step with the source, what it would write. It
     * is read on a production site alone; no other site ever writes.
     */
    public const string WRITES_ENABLED = 'sourceRollWritesEnabled';

    /**
     * Whether memberships are switched to this system on their own. Turned on, each hour the system
     * switches every membership the old system bills that is ready, as an admin's switch would, refreshing
     * from the old system first one that was not refreshed in the last 15 minutes. One that is not ready,
     * or that needs a reason, is left for an admin. Off, only an admin switches. It is read on a production
     * site alone; no other site switches on its own.
     */
    public const string AUTOMATIC_SWITCH_ENABLED = 'automaticSwitchEnabled';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::WRITES_ENABLED, SettingType::Boolean, false),
            new SettingDeclaration(self::AUTOMATIC_SWITCH_ENABLED, SettingType::Boolean, false),
        ];
    }
}
