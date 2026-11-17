<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SecondFactors;

use App\ApiClient\ApiClient;
use App\ApiClient\ConfirmAuthenticatorSetUpRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/security/secondFactors/authenticators`: confirm a new authenticator app with the first
 * code it made (docs/design.md SEC-2, `confirmAuthenticatorSetUp`). The person's new recovery codes, which
 * come with every factor set up, are on the page that answers this press and on no other: they are never
 * put in the session, a log line, an address or a later page, and the page is not stored. Its Done goes on
 * to the page a sign-in kept while a set-up was due ({@see FinishSecondFactors}).
 *
 * The operation asks no reauthentication: the set-up waiting in this browser is the gate. So a refusal is shown
 * and never sent round for a reauthentication, and the form is never kept, since it holds the code. A set-up that no
 * longer waits (`notFound`) is answered on the second factors page, where it is begun again; any other
 * refusal on the form drawn again for the same set-up, with the name typed put back and the code field
 * empty (the code is never flashed, App\Support\SecretFields).
 */
final readonly class ConfirmAuthenticatorSetUp
{
    /** The form's name on the page that confirms an app. */
    public const string FORM = 'confirmAuthenticator';

    /** What a set-up's id may be, as the route of the form drawn again takes it. */
    private const string SET_UP_ID = '/^[A-Za-z0-9]{1,64}$/';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose app it is.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show, logging the developer's message.
     * @param  AdminFeedback  $feedback  Where the refusal is kept for the page drawn next.
     * @param  UrlGenerator  $urls  The pages a refusal leads back to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Confirm the app and show the new recovery codes, once. The same confirm answered again, after a
     * first whose page was lost, is answered with no codes, and the page says where new ones are made.
     *
     * @param  Request  $request  The form: `setUpId`, `name` and `code`.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $setUpId = FormInput::text($request, 'setUpId');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->back($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', $setUpId);
        }
        $confirmed = $this->api->confirmAuthenticatorSetUp($token->personId, new ConfirmAuthenticatorSetUpRequest($setUpId, FormInput::text($request, 'name'), FormInput::text($request, 'code')));
        if ($confirmed instanceof Refusal) {
            return $this->back($request, $confirmed, 'confirmAuthenticatorSetUp', $setUpId);
        }

        return new Response($this->views->make('portal.secondFactors.codes', [
            'title' => 'The app was set up',
            'lead' => $confirmed->recoveryCodes === []
                ? $confirmed->authenticator->name.' is now set up as a second factor. Its recovery codes were shown when it was first confirmed, and are not shown again: if you did not keep them, generate new ones from your second factors.'
                : $confirmed->authenticator->name.' is now set up as a second factor. These are your new recovery codes. Any codes you had before no longer work.',
            'codes' => $confirmed->recoveryCodes,
        ])->render(), 201);
    }

    /**
     * Back to the form drawn again for the same set-up, with the refusal beside it, or to the second
     * factors page for a set-up that no longer waits. Only the name is put back.
     *
     * @param  Request  $request  The form.
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation that refused, for the log.
     * @param  string  $setUpId  The set-up the form named.
     */
    private function back(Request $request, Refusal $refusal, string $operation, string $setUpId): RedirectResponse
    {
        $shown = $this->refusals->forPerson($refusal, $operation);
        $gone = $shown->knownCode() === RefusalCode::NotFound || preg_match(self::SET_UP_ID, $setUpId) !== 1;
        $this->feedback->refused($shown, $gone ? BeginAuthenticatorSetUp::FORM : self::FORM);
        $request->flashOnly(['name']);

        return new RedirectResponse($gone ? $this->urls->route('portal.secondFactors') : $this->urls->route('portal.secondFactors.confirmForm', ['setUpId' => $setUpId]), 303);
    }
}
