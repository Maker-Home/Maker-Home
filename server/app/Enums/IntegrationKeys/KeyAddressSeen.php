<?php

declare(strict_types=1);

namespace App\Enums\IntegrationKeys;

use App\Services\IntegrationKeys\KeyAddresses;

/**
 * What a key's call says of the address it came from (docs/design.md SEC-28, API-22): the first address
 * the key ever called from, an address it has not called from within the days an address is remembered,
 * or one it has. Decided by {@see KeyAddresses} at each call, and never
 * stored.
 */
enum KeyAddressSeen: string
{
    /** The first address the key ever called from: it went into use there. */
    case First = 'first';

    /** An address the key has called from before, but not from this one within the days remembered. */
    case New = 'new';

    /** An address the key called from within the days remembered. */
    case Known = 'known';
}
