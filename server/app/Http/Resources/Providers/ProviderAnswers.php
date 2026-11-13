<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

use App\Services\Integrations\ProviderFaults;
use App\Services\Integrations\ProviderSettingValues;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\IncomingWebhookAddresses;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Makes the answer for installed providers (docs/design.md INT-2, INT-6, INT-9): each with its settings
 * as an admin may see them, its address for incoming calls and its recent faults.
 */
final readonly class ProviderAnswers
{
    /**
     * @param  ProviderSettingValues  $settings  The settings as an admin may see them.
     * @param  IncomingWebhookAddresses  $addresses  Each provider's address for incoming calls.
     * @param  ProviderFaults  $faults  The recent faults.
     */
    public function __construct(
        private ProviderSettingValues $settings,
        private IncomingWebhookAddresses $addresses,
        private ProviderFaults $faults,
    ) {}

    /**
     * The answer for one provider.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return Provider|Refusal A refusal with code `notFound` should no answer be made for it.
     */
    public function one(InstalledProvider $provider): Provider|Refusal
    {
        return $this->many([$provider])[0] ?? StandardRefusals::notFound();
    }

    /**
     * The answers for some providers.
     *
     * @param  list<InstalledProvider>  $providers  The providers.
     * @return list<Provider>
     */
    public function many(array $providers): array
    {
        $counts = $this->faults->recentCounts();
        $answers = [];
        foreach ($providers as $provider) {
            $answers[] = Provider::of($provider, $provider->manifest->capability->listed(), $this->settings->views($provider), $this->addresses->of($provider), $counts[$provider->recordId ?? 0] ?? 0);
        }

        return $answers;
    }
}
