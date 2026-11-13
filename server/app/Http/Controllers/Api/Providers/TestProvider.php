<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Providers;

use App\Http\Resources\Providers\ProviderTestResult;
use App\Services\Integrations\ProviderAdministration;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Run a provider's test (docs/design.md ADM-4, INT-11, SEC-65): its own test against its outside system,
 * with the settings as saved, in any state. A provider that does not fit, or that throws, times out or
 * answers nonsense, has not passed, and its fault is recorded. It takes an idempotency key, so a repeat
 * is answered with the first answer and the outside system is not called again.
 */
final readonly class TestProvider
{
    /**
     * @param  ProviderAdministration  $administration  Runs the test.
     */
    public function __construct(private ProviderAdministration $administration) {}

    /**
     * Run it.
     *
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return ProviderTestResult|Refusal A refusal with code `addressRefused` when an address in its settings
     *                                    may not be called.
     */
    public function __invoke(InstalledProvider $providerId): ProviderTestResult|Refusal
    {
        $outcome = $this->administration->test($providerId);

        return $outcome instanceof Refusal ? $outcome : ProviderTestResult::of($outcome);
    }
}
