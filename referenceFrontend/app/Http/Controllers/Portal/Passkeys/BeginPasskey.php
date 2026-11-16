<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Passkeys;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/security/passkeySetUps`: begin a passkey's set-up in this browser (docs/design.md
 * POR-16, SEC-2, `beginPasskeySetUp`), which asks a reauthentication each time; the reauthentication is asked as for any
 * portal form ({@see FormOutcome}), and the form, which holds only the name, is sent again once it is
 * given. The answer is the page that makes the passkey: its form carries the options the server made for
 * the frontend's own address, untouched, for `public/assets/passkey.js`, which runs the browser's call
 * and sends what it made to {@see RegisterPasskey}. The name typed here goes on with it.
 */
final readonly class BeginPasskey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose passkey it is.
     * @param  FormOutcome  $outcome  Back to the passkeys page on a refusal, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  The passkeys page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Begin the set-up and draw the page that makes the passkey.
     *
     * @param  Request  $request  The form, with the passkey's name.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.security.passkeys');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPasskeys::ADD_FORM, $backTo);
        }
        $setUp = $this->api->beginPasskeySetUp($token->personId);
        if ($setUp instanceof Refusal) {
            return $this->outcome->refused($request, $setUp, 'beginPasskeySetUp', ShowPasskeys::ADD_FORM, $backTo, ['personId' => $token->personId]);
        }

        return new Response($this->views->make('portal.passkeys.make', [
            'setUpId' => $setUp->setUpId,
            'options' => $setUp->options,
            'name' => FormInput::text($request, 'name'),
            'numberAddress' => ShowPasskeys::isNumberAddress($request),
        ])->render());
    }
}
