<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Security;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\MakePersonalTokenRequest;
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
 * `POST /portal/security/personalTokens`: make a personal token for one's own scripts (docs/design.md
 * POR-16, API-18, `makePersonalToken`), which asks for a reauthentication each time: the browser is sent to
 * give one and the form is offered to send again once it is given (App\Services\Admin\Reauthentications). The
 * token is shown on the page that answers this request and on no other: it is never put in the session,
 * a log line or a later page, and the page is not stored (SEC-62).
 */
final readonly class MakePersonalToken
{
    /** The form's name on the security page. */
    public const string FORM = 'makeToken';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose token it is.
     * @param  FormOutcome  $outcome  Back to the security page, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  The security page.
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
     * Make the token and show it, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.security');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $made = $this->api->makePersonalToken($token->personId, new MakePersonalTokenRequest(FormInput::text($request, 'name')));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'makePersonalToken', self::FORM, $backTo, ['personId' => $token->personId]);
        }

        return new Response($this->views->make('portal.security.made', ['made' => $made])->render(), 201);
    }
}
