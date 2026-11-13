<?php

declare(strict_types=1);

namespace App\Support\Hooks;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The setting of how long the delivery log of outgoing webhooks is kept (docs/design.md INT-8, ADM-5):
 * a delivery that is not waiting is kept for this many days after it last changed, long enough to read
 * and replay one a receiver reports weeks later.
 */
final class HookLogSettings
{
    /** How many days a delivery is kept after it last changed. */
    public const string DELIVERY_KEEP_DAYS = 'hookDeliveryKeepDays';

    /** The days until the setting is changed. */
    public const int DEFAULT_DELIVERY_KEEP_DAYS = 90;

    /**
     * The setting, as it is declared.
     */
    public static function declaration(): SettingDeclaration
    {
        return new SettingDeclaration(self::DELIVERY_KEEP_DAYS, SettingType::Integer, self::DEFAULT_DELIVERY_KEEP_DAYS);
    }
}
