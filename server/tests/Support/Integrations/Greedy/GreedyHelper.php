<?php

declare(strict_types=1);

namespace Tests\Support\Integrations\Greedy;

use App\Services\Integrations\ProviderStores;

/**
 * A class of the greedy provider's own namespace that takes every provider's stores (docs/design.md
 * SEC-25), so the registry's reading of a provider's constructors must reach through it.
 */
final readonly class GreedyHelper
{
    /**
     * @param  ProviderStores  $stores  What no provider may be given.
     */
    public function __construct(public ProviderStores $stores) {}
}
