<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPasswordFromLinkRequest;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\LinkPaths;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /signIn/newPassword`: set the password typed from the reset link this browser opened
 * (docs/design.md SEC-20, R141), by `setPasswordFromLink`. The password is passed on in the body of that
 * one call and kept nowhere: it is never flashed back, and the page is drawn again empty after a refusal.
 * Signed in, the browser goes on to the finish of a sign-in; with the second factor to give for the link
 * first, to its step. A password the account does not take comes back to the page with the server's
 * words beside the field; a link that does not work leads to the page that says so.
 */
final readonly class SetNewPassword
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  LinkPages  $pages  Where the answer leads.
     */
    public function __construct(
        private ApiClient $api,
        private LinkPages $pages,
    ) {}

    /**
     * Set it.
     *
     * @param  Request  $request  The form, with the field `password`.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $password = $request->request->get('password');
        $set = $this->api->setPasswordFromLink(new SetPasswordFromLinkRequest(is_string($password) ? $password : ''));
        if ($set instanceof Refusal) {
            return $this->pages->refused($set, 'setPasswordFromLink', LinkPaths::NEW_PASSWORD);
        }

        return $this->pages->next($set);
    }
}
