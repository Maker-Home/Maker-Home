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
 * Enable a provider, wind it down or switch it off (docs/design.md INT-12, INT-15, SEC-25, R213). Whether
 * it fits is asked only of in use: one built for another version of its interface, changed since an admin
 * accepted it or held back on a developer's machine is refused in use alone. Closing, history only and
 * off are each refused while a setting still sends work to it, such as the transport email or alerts go
 * by, and off is also refused while calls for it still wait to be processed or people's chat accounts are
 * tied at it. A provider that does not fit is handed to nothing, so none of these is asked of it, but for
 * one that does not fit only because an update waits, which closing and history only accept. Two changes
 * of state go one after the other. Its first change makes its record, so enabling it is in the audit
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
