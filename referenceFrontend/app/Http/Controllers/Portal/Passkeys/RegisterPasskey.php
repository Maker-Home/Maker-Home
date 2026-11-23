<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Passkeys;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RegisterPasskeyRequest;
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
 * `POST /portal/security/passkeys`: register the passkey or security key the browser made for the set-up
 * waiting in it (docs/design.md POR-16, SEC-2, `registerPasskey`). The answer is the page that says it
 * was added, at which address it works, and the person's new recovery codes, which are on that page and
 * nowhere else: never in the session, a log line or a later page, and the page is not stored (SEC-62).
 *
 * The browser's answer is a sign-in secret (App\Support\SecretFields): it is passed on in the call's body
 * and kept nowhere. So a refusal is never sent round a reauthentication, which would keep the form: it asks none,
 * the set-up waiting being its gate. The browser goes back to How you sign in with the API's words at the
 * top of its card of second factors, and the name alone kept, which the button that adds one carries to
 * the next try.
 */
final readonly class RegisterPasskey
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose passkey it is.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it, logged without the answer.
     * @param  AdminFeedback  $feedback  Where the refusal is kept for How you sign in.
     * @param  UrlGenerator  $urls  How you sign in.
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
     * Register the passkey and show the new recovery codes, once.
     *
     * @param  Request  $request  The form, with the name and the browser's answer.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken');
        }
        $registered = $this->api->registerPasskey($token->personId, new RegisterPasskeyRequest(FormInput::text($request, 'setUpId'), FormInput::text($request, 'name'), FormInput::text($request, 'answer')));
        if ($registered instanceof Refusal) {
            return $this->refused($request, $registered, 'registerPasskey');
        }

        return new Response($this->views->make('portal.passkeys.made', ['registered' => $registered])->render(), 201);
    }

    /**
     * Back to How you sign in with the refusal in its card of second factors and the name kept.
     *
     * @param  Request  $request  The form.
     * @param  Refusal  $refusal  The API's refusal, or the portal's own.
     * @param  string  $operation  The operation that refused, for the log.
     */
    private function refused(Request $request, Refusal $refusal, string $operation): RedirectResponse
    {
        $this->feedback->refused($this->refusals->forPerson($refusal, $operation), BeginPasskey::FORM);
        $request->flashOnly(['name']);

        return new RedirectResponse($this->urls->route('portal.security.signIn'), 303);
    }
}
