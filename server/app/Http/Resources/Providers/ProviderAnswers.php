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
 * as an admin may see them, its address for incoming calls and its recent faults. A provider of a
 * capability the API does not name yet is not answered, as one that does not exist.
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
     * Whether the API names the provider's capability, and so answers for it.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    public static function isListed(InstalledProvider $provider): bool
    {
        return $provider->manifest->capability->listed() !== null;
    }

    /**
     * The answer for one provider.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @return Provider|Refusal A refusal with code `notFound` for a capability the API does not name yet.
     */
    public function one(InstalledProvider $provider): Provider|Refusal
    {
        return $this->many([$provider])[0] ?? StandardRefusals::notFound();
    }

    /**
     * The answers for some providers, leaving out any of a capability the API does not name yet.
     *
     * @param  list<InstalledProvider>  $providers  The providers.
     * @return list<Provider>
     */
    public function many(array $providers): array
    {
        $counts = $this->faults->recentCounts();
        $answers = [];
        foreach ($providers as $provider) {
            $capability = $provider->manifest->capability->listed();
            if ($capability !== null) {
                $answers[] = Provider::of($provider, $capability, $this->settings->views($provider), $this->addresses->of($provider), $counts[$provider->recordId ?? 0] ?? 0);
            }
        }

        return $answers;
    }
}
