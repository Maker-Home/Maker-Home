<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\BackupDestinationInterface;
use App\Contracts\Capabilities\PluginAbility;

/**
 * The optional abilities of a {@see BackupDestinationInterface} (docs/design.md INT-4, OPS-34, OPS-35).
 */
enum BackupDestinationAbility: string implements PluginAbility
{
    /** It gives a stored backup back, so that a restore can be tested from it. */
    case GivesBack = 'givesBack';

    /** It lists the backups it holds. */
    case Lists = 'lists';

    /** It removes a backup it holds. */
    case Removes = 'removes';
}
