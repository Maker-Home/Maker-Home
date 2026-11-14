<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * An optional ability of a capability contract (docs/design.md INT-4): what one plugin of the
 * capability can do and another cannot. Each contract names its abilities as a backed enum that
 * implements this, a plugin declares the ones it has in its manifest, and the core asks before it
 * relies on one. It never guesses from the plugin's name.
 */
interface PluginAbility extends \BackedEnum {}
