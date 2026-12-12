<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\SecurityForms;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/security/password`: the form that changes the person's own password (docs/design.md
 * POR-16, SEC-59, D200). The page reads how long a new password must be (`readSignInSecurity`) and begins
 * the reauthentication the change asks (`beginReauthentication` for `changeOwnPassword`), so the form carries the
 * ways to give it beside the new password, the password in use among them where the server asks it, and
 * one post gives the reauthentication and makes the change ({@see ChangePassword}). Where the post before gave the
 * reauthentication and the change was refused, no reauthentication is begun: the reauthentication given still counts, the page says so,
 * and its post sends the change alone. Every password field is drawn empty, after a refusal too.
 */
final readonly class ShowPasswordForm
{
    /** The page's title. */
    public const string TITLE = 'Change your password';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose password it is.
     * @param  SecurityForms  $forms  Begins the reauthentication.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  Session  $session  What the last post left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private SecurityForms $forms,
        private PortalResponses $responses,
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
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::TITLE);
        }
        $security = $this->api->readSignInSecurity($token->person->id);
        if ($security instanceof Refusal) {
            return $this->responses->refusedPage($security, 'readSignInSecurity', self::TITLE);
        }
        $reauthentication = $this->forms->reauthenticated(ChangePassword::OPERATION) ? null : $this->forms->begin(ChangePassword::OPERATION, $token->person->id);
        if ($reauthentication instanceof Refusal) {
            return $this->responses->refusedPage($reauthentication, 'beginReauthentication', self::TITLE);
        }

        return new Response($this->views->make('portal.signInSecurity.password', [
            'security' => $security,
            'reauthentication' => $reauthentication,
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
