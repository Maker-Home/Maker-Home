<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Passkeys;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/security/passkeys/{passkeyId}`: remove one of the person's passkeys or security keys,
 * of this frontend's address or of another (docs/design.md POR-16, SEC-2, `removePasskey`), which asks a
 * reauthentication each time, asked as for any portal form ({@see FormOutcome}). What follows from it, recovery
 * codes going with the last second factor and a role's powers off until another is set up, is the
 * server's to do and to tell. The answer, and a refusal, go back to How you sign in.
 */
final readonly class RemovePasskey
{
    /** The name of the Remove buttons, for a refusal shown in the card of second factors. */
    public const string FORM = 'removePasskey';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose passkey it is.
     * @param  FormOutcome  $outcome  Back to How you sign in, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  How you sign in.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the passkey.
     *
     * @param  Request  $request  The form.
     * @param  string  $passkeyId  The passkey's id.
     */
    public function __invoke(Request $request, string $passkeyId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security.signIn');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $removed = $this->api->removePasskey($token->person->id, $passkeyId);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removePasskey', self::FORM, $backTo, ['personId' => $token->person->id, 'passkeyId' => $passkeyId]);
        }

        return $this->outcome->done($request, $backTo, 'The passkey or security key was removed. It no longer signs you in.');
    }
}
