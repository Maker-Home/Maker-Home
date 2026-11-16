<?php

declare(strict_types=1);

namespace App\Enums\System;

use App\Support\System\SystemSettings;

/**
 * A detail of the organization that every frontend shows, and that starts as a placeholder until an admin
 * sets it (docs/design.md OPS-9, QUE-1): its name, its time zone and its currency.
 */
enum OrganizationDetail: string
{
    /** What the organization calls itself. */
    case Name = 'name';

    /** The time zone its days and times are shown in. */
    case TimeZone = 'timeZone';

    /** The currency its money is counted in. */
    case Currency = 'currency';

    /**
     * The setting that holds the detail.
     */
    public function setting(): string
    {
        return match ($this) {
            self::Name => SystemSettings::ORGANIZATION_NAME,
            self::TimeZone => SystemSettings::ORGANIZATION_TIME_ZONE,
            self::Currency => SystemSettings::ORGANIZATION_CURRENCY,
        };
    }
}
