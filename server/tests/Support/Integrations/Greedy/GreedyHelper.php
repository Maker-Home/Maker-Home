<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Greedy;

use App\Services\Integrations\PluginStores;

/**
 * A class of the greedy plugin's own namespace that takes every plugin's stores (docs/design.md
 * SEC-25), so the registry's reading of a plugin's constructors must reach through it.
 */
final readonly class GreedyHelper
{
    /**
     * @param  PluginStores  $stores  What no plugin may be given.
     */
    public function __construct(public PluginStores $stores) {}
}
