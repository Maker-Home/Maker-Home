<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

use App\Enums\RateLimits\SecurityEventKind;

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
     * The use a security event of a kind counted, or null for a kind that is no use of a key.
     *
     * @param  SecurityEventKind  $kind  The event's kind.
     */
    public static function counted(SecurityEventKind $kind): ?self
    {
        return match ($kind) {
            SecurityEventKind::KeyNewAddress => self::NewAddress,
            SecurityEventKind::KeyUnusualVolume => self::UnusualVolume,
            default => null,
        };
    }

    /**
     * The security event's kind that counts this use.
     */
    public function eventKind(): SecurityEventKind
    {
        return match ($this) {
            self::NewAddress => SecurityEventKind::KeyNewAddress,
            self::UnusualVolume => SecurityEventKind::KeyUnusualVolume,
        };
    }
}
