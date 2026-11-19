<?php

declare(strict_types=1);

namespace App\Support\Integrations;

use App\Enums\Integrations\PluginState;

/**
 * A plugin in use that is handed to nothing, with why (docs/design.md INT-12, R220): it does not fit, or
 * its folder is missing.
 */
final readonly class WaitingPlugin
{
    /**
     * @param  string  $name  Its name.
     * @param  PluginState  $state  The state an admin gave it, one it is handed in.
     * @param  string  $reason  Why it is handed to nothing, for an admin.
     */
    public function __construct(
        public string $name,
        public PluginState $state,
        public string $reason,
    ) {}
}
