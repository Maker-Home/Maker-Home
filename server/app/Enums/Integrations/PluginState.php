<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * Whether a plugin is on or off (docs/design.md INT-15), and nothing else is its state. What a plugin
 * still has to do is worked out from the records. A plugin whose folder is in place and that no admin
 * has enabled is off.
 */
enum PluginState: string
{
    /** On: the core is handed it, and it has an address for incoming calls. */
    case InUse = 'inUse';

    /** Off: the core is never handed it, and it has no address for incoming calls. */
    case Off = 'off';
}
