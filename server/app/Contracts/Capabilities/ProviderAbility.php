<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * An optional ability of a capability contract (docs/design.md INT-4): what one provider of the
 * capability can do and another cannot. Each contract names its abilities as a backed enum that
 * implements this, a provider declares the ones it has in its manifest, and the core asks before it
 * relies on one. It never guesses from the provider's name.
 */
interface ProviderAbility extends \BackedEnum {}
