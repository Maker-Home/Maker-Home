<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Providers;

use App\Http\Requests\Providers\ChangeProviderStateRequest;
use App\Http\Resources\Providers\Provider;
use App\Http\Resources\Providers\ProviderAnswers;
use App\Services\Integrations\ProviderAdministration;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Enable a provider, wind it down or switch it off (docs/design.md INT-12, INT-15, SEC-25): a provider
 * built for another version of its interface is refused anything but off, and a provider is switched off
 * only when nothing still depends on it. Its first change makes its record, so enabling it is in the audit
 * trail. The operation asks for a fresh proof each time.
 */
final readonly class ChangeProviderState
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
     * Change it.
     *
     * @param  ChangeProviderStateRequest  $request  The state.
     * @param  InstalledProvider  $providerId  The provider the path named.
     * @return Provider|Refusal A refusal with code `interfaceVersionMismatch` or `stillDependedOn`.
     */
    public function __invoke(ChangeProviderStateRequest $request, InstalledProvider $providerId): Provider|Refusal
    {
        $changed = $this->administration->changeState($providerId, $request->state());

        return $changed instanceof Refusal ? $changed : $this->answers->one($changed);
    }
}
