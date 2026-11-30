<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\SignInSecurity;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeOwnPasswordRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\SecurityForms;
use App\Support\Admin\AnswersWith;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/security/password`: change the person's own password (docs/design.md POR-16, SEC-59,
 * D200, `changeOwnPassword`). The one post gives the reauthentication the page began, with the way the person
 * answered and the password in use where the server asked it, and then sends the new password, so
 * nothing waits on the frontend while the reauthentication does. A form that answered no way, as after the reauthentication was
 * given by an emailed link, sends the change alone, and the server says whether a reauthentication is still owed.
 *
 * A refusal of either goes back to the form in the server's words, with the field at fault marked and
 * every field empty: the new password, the password in use and the answer are secrets, and none is put in
 * the session, a log line or the page (SEC-19, LOG-3). Done, the browser goes on to the page of how the
 * person signs in, which says so.
 */
#[AnswersWith(PageReason::SignInSecret)]
final readonly class ChangePassword
{
    /** The operation the change is, and the reauthentication is asked for. */
    public const string OPERATION = 'changeOwnPassword';

    /** The form's name on its page. */
    public const string FORM = 'password';

    /** The new password's field, as the operation names it. */
    public const string PASSWORD_FIELD = 'password';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose password it is.
     * @param  SecurityForms  $forms  Gives the reauthentication, and where the browser goes next.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private SecurityForms $forms,
        private UrlGenerator $urls,
    ) {}

    /**
     * Give the reauthentication, then change the password.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.security.password');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->forms->back($request, $this->forms->shown($token ?? PortalRefusals::unreadable(), 'readCurrentToken'), self::FORM, $backTo);
        }
        $refused = $this->forms->prove($request, self::OPERATION);
        if ($refused !== null) {
            return $this->forms->back($request, $refused, self::FORM, $backTo);
        }
        $changed = $this->api->changeOwnPassword($token->person->id, new ChangeOwnPasswordRequest(FormInput::text($request, self::PASSWORD_FIELD)));
        if ($changed instanceof Refusal) {
            return $this->forms->back($request, $this->forms->shown($changed, self::OPERATION), self::FORM, $backTo);
        }

        return $this->forms->done($this->urls->route('portal.security.signIn'), 'Your password was changed. Every other browser you were signed in on is signed out.');
    }
}
