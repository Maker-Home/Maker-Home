<?php

declare(strict_types=1);

namespace App\Support\BillingSwitch;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of the billing switch (docs/design.md MIG-42): whether the hourly job writes the import
 * source's member roll.
 */
final readonly class BillingSwitchSettings
{
    /**
     * Whether the old system's member roll is written. Turned on, each hour the system changes the old
     * system's record of each person it bills to match them here: it switches their membership on or off
     * there, and adds a person who joined here, with the key saved for writing. Off, it changes nothing
     * there and only shows, on each item of the queue Out of step with the source, what it would write. It
     * is read on a production site alone; no other site ever writes.
     */
    public const string WRITES_ENABLED = 'sourceRollWritesEnabled';

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::WRITES_ENABLED, SettingType::Boolean, false),
        ];
    }
}
