<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Passkeys\BeginPasskey;
use App\Http\Controllers\Portal\SecondFactors\FinishSecondFactors;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/signIn`: everything about how the person signs in, on one page (docs/design.md
 * POR-16, SEC-2, API-13, D199): their sign-in address and password as `readSignInSecurity` answers them,
 * each with the way to the page that changes it; every second factor they have as `readSecondFactors`
 * answers them, authenticator apps and passkeys and security keys in one list, each with Remove, and the
 * buttons that add each type; how many recovery codes are left, with the button that makes new ones; and
 * whether a set-up is due because they hold a role or teach a class and have none. While a sign-in keeps a
 * page to go on to once the set-up is done, Continue is offered, which goes on to it
 * ({@see FinishSecondFactors}). A change made from here comes back here and says so. No secret and no code
 * is ever on this page: each is on the page that answers the press that makes it.
 *
 * A browser refuses passkeys at an address that is a number, as a development machine may be reached, so
 * the page says so beside the button that adds one where the request came to one.
 */
final readonly class ShowSignInSecurity
{
    /** The page's title. */
    public const string TITLE = 'How you sign in';

    /** The warning that a set-up is due, a part of the page, drawn empty when none is. */
    public const string SET_UP_DUE = 'signInSetUpDue';

    /** The card of the person's sign-in address and password, a part of the page. */
    public const string SIGN_IN = 'signInSecurity';

    /** The card of the person's second factors, a part of the page. */
    public const string SECOND_FACTORS = 'signInSecondFactors';

    /** The card of the person's recovery codes, a part of the page. */
    public const string RECOVERY_CODES = 'signInRecoveryCodes';

    /** Every part of the page, which the page's own tab redraws in place. */
    public const string PARTS = self::SET_UP_DUE.' '.self::SIGN_IN.' '.self::SECOND_FACTORS.' '.self::RECOVERY_CODES;

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose sign-in it is.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, whose host says whether passkeys can work here at all.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $security = $this->api->readSignInSecurity($token->personId);
        if ($security instanceof Refusal) {
            return $this->answers->refusedPage($security, 'readSignInSecurity', self::TITLE);
        }
        $factors = $this->api->readSecondFactors($token->personId);
        if ($factors instanceof Refusal) {
            return $this->answers->refusedPage($factors, 'readSecondFactors', self::TITLE);
        }

        return new Response($this->views->make('portal.signInSecurity.show', [
            'security' => $security,
            'factors' => $factors,
            'continues' => $this->session->has(FinishSecondFactors::AFTER_SET_UP),
            'numberAddress' => BeginPasskey::isNumberAddress($request),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
