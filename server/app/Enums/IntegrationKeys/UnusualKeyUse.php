<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

use App\Enums\RateLimits\SecurityEventType;

/**
 * An unusual use of an integration key (docs/design.md SEC-28, PRM-12): what a security event about the
 * key counted, as the key's answer names it, so a system admin can judge it before revoking the key.
 */
enum UnusualKeyUse: string
{
    /** The key called from an address it had not called from within the days they are kept. */
    case NewAddress = 'newAddress';

    /** The key's calls on a day were far above its own recent days. */
    case UnusualVolume = 'unusualVolume';

    /**
     * The use a security event of a type counted, or null for a type that is no use of a key.
     *
     * @param  SecurityEventType  $type  The event's type.
     */
    public static function counted(SecurityEventType $type): ?self
    {
        return match ($type) {
            SecurityEventType::KeyNewAddress => self::NewAddress,
            SecurityEventType::KeyUnusualVolume => self::UnusualVolume,
            default => null,
        };
    }

    /**
     * The security event's type that counts this use.
     */
    public function eventType(): SecurityEventType
    {
        return match ($this) {
            self::NewAddress => SecurityEventType::KeyNewAddress,
            self::UnusualVolume => SecurityEventType::KeyUnusualVolume,
        };
    }
}
