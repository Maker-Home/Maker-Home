<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Support\Integrations\InstalledProvider;

/**
 * What each part does when an admin gives a provider a state it is handed in (docs/design.md INT-15,
 * OPS-13): work that waited for it while it could not be handed out goes on. The incoming webhooks part
 * adds the pushing of the jobs for its waiting calls, in its own service provider. Each step runs inside
 * the admin's change, so what it pushes commits with it.
 */
final class ProviderResumption
{
    /** @var list<\Closure(InstalledProvider): void> The steps. */
    private array $steps = [];

    /**
     * Add a step.
     *
     * @param  \Closure(InstalledProvider): void  $step  What a part does for the provider, as it now is.
     */
    public function add(\Closure $step): void
    {
        $this->steps[] = $step;
    }

    /**
     * Take every step for a provider that is handed out again.
     *
     * @param  InstalledProvider  $provider  The provider, as it now is.
     */
    public function resume(InstalledProvider $provider): void
    {
        foreach ($this->steps as $step) {
            $step($provider);
        }
    }
}
