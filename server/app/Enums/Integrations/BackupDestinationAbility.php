<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

use App\Contracts\Capabilities\BackupDestination;
use App\Contracts\Capabilities\ProviderAbility;

/**
 * The optional abilities of a {@see BackupDestination} (docs/design.md INT-4, OPS-34, OPS-35).
 */
enum BackupDestinationAbility: string implements ProviderAbility
{
    /** It gives a stored backup back, so that a restore can be tested from it. */
    case GivesBack = 'givesBack';

    /** It lists the backups it holds. */
    case Lists = 'lists';

    /** It removes a backup it holds. */
    case Removes = 'removes';
}
