<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\ProviderAbility;
use App\Contracts\Capabilities\StorageProvider;

/**
 * The optional abilities of a {@see StorageProvider} (docs/design.md INT-4, section 6.2).
 */
enum StorageProviderAbility: string implements ProviderAbility
{
    /** It lists the locations of the objects it holds, a page at a time. */
    case Lists = 'lists';
}
