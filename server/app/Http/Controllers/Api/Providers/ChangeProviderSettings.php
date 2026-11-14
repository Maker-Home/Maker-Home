<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Providers;

use App\Http\Requests\Providers\ChangeProviderSettingsRequest;
use App\Http\Resources\Providers\Provider;
use App\Http\Resources\Providers\ProviderAnswers;
use App\Services\Integrations\ProviderAdministration;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Change a provider's keys and settings (docs/design.md INT-6, SEC-4, SEC-65): only the settings its
 * manifest declares, each of its declared type; a null takes a value away. A secret is stored encrypted
 * and never shown again. An address is checked as it is saved, and again at every call. A change that
 * gives, changes or takes away a secret is told to the board afterwards. The operation asks for a fresh
 * proof each time.
 */
final readonly class ChangeProviderSettings
{
    /**
     * @param  ProviderAdministration  $administration  Makes the change.
     * @param  ProviderAnswers  $answers  Makes the answer.
     */
    public function __construct(
        private ProviderAdministration $administration,
        private ProviderAnswers $answers,
    ) {}

    /**
     * Change them.
     *
     * @param  ChangeProviderSettingsRequest  $request  The values.
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return Provider|Refusal A refusal with code `malformed` for a key the manifest does not declare or a
     *                          value of another type; `addressRefused` for an address that may not be called.
     */
    public function __invoke(ChangeProviderSettingsRequest $request, InstalledProvider $providerId): Provider|Refusal
    {
        $changed = $this->administration->changeSettings($providerId, $request->values());

        return $changed instanceof Refusal ? $changed : $this->answers->one($changed);
    }
}
