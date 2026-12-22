<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\PluginAbility;
use App\Contracts\Capabilities\StorageInterface;

/**
 * The optional abilities of a {@see StorageInterface} (INT-4, docs/design.md section 6.2).
 */
enum StorageAbility: string implements PluginAbility
{
    /** It lists the paths of every object it holds, a page at a time. */
    case Lists = 'lists';
}
