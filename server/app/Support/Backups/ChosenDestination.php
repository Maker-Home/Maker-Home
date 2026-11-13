<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Contracts\Capabilities\BackupDestination;

/**
 * The destination the backups go to now (docs/design.md OPS-34): the provider's name, the provider as the
 * registry hands it out, guarded, and the optional abilities it declares, which the core asks about
 * before it relies on one (INT-4).
 */
final readonly class ChosenDestination
{
    /**
     * @param  string  $name  The provider's name.
     * @param  BackupDestination  $destination  The provider, guarded.
     * @param  bool  $givesBack  Whether it gives a stored backup back.
     * @param  bool  $lists  Whether it lists what it holds.
     * @param  bool  $removes  Whether it removes a backup it holds.
     */
    public function __construct(
        public string $name,
        public BackupDestination $destination,
        public bool $givesBack,
        public bool $lists,
        public bool $removes,
    ) {}
}
