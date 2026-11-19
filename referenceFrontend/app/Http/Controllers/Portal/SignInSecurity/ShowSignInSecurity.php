<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/signIn`: how the person signs in, as `readSignInSecurity` answers it, with the
 * way to each of the portal's pages that change it (docs/design.md POR-16, API-13, D199): the password,
 * the sign-in address and the second factors. A change made on one of them comes back here and says so.
 */
final readonly class ShowSignInSecurity
{
    /** The page's title. */
    public const string TITLE = 'How you sign in';

    /** The card of the person's sign-in, a part of the page that the page's own tab redraws in place. */
    public const string SIGN_IN = 'signInSecurity';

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
     */
    public function __invoke(): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->answers->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $security = $this->api->readSignInSecurity($token->personId);
        if ($security instanceof Refusal) {
            return $this->answers->refusedPage($security, 'readSignInSecurity', self::TITLE);
        }

        return new Response($this->views->make('portal.signInSecurity.show', [
            'security' => $security,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
