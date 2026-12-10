<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

/**
 * One entry of the core's list a map of picks is keyed by (docs/design.md INT-17), with what its fields are
 * set to. An entry kept that the list no longer holds, such as a payment plugin turned off, is given too.
 */
final readonly class PluginSettingEntry
{
    /**
     * @param  string  $key  The entry's key, which a change sends.
     * @param  string  $name  Its name, for the screen.
     * @param  list<PluginSettingPick>  $picks  Its fields that are set, in the manifest's order.
     */
    public function __construct(
        public string $key,
        public string $name,
        public array $picks,
    ) {}
}
