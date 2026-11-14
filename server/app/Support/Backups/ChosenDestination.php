<?php

declare(strict_types=1);

namespace App\Support\Backups;

use App\Contracts\Capabilities\BackupDestinationInterface;

/**
 * The destination the backups go to now (docs/design.md OPS-34): the plugin's name, the plugin as the
 * registry hands it out, guarded, and the optional abilities it declares, which the core asks about
 * before it relies on one (INT-4).
 */
final readonly class ChosenDestination
{
    /**
     * @param  string  $name  The plugin's name.
     * @param  BackupDestinationInterface  $destination  The plugin, guarded.
     * @param  bool  $givesBack  Whether it gives a stored backup back.
     * @param  bool  $lists  Whether it lists what it holds.
     * @param  bool  $removes  Whether it removes a backup it holds.
     */
    public function __construct(
        public string $name,
        public BackupDestinationInterface $destination,
        public bool $givesBack,
        public bool $lists,
        public bool $removes,
    ) {}
}
