<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetPasswordFromLinkRequest;
use App\Enums\PageReason;
use App\Services\Checkout\ChallengePages;
use App\Services\SignIn\LinkPages;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /sign-in/new-password`: set the password typed from the set-up link or the reset link this browser
 * opened (docs/design.md SEC-20, MEM-4, OPS-31, R141), by `setPasswordFromLink`, which names the opening the
 * server gave that link. The password is passed on in the body of that one call and kept nowhere: it is never
 * flashed back, and the page is drawn again empty after a refusal. Signed in, the browser goes on to the
 * finish of a sign-in; with the second factor to give for the link first, to its step. A password the account
 * does not take comes back to the page with the server's words beside the field; a link that does not work
 * comes back to the page, which says so.
 *
 * The form carries the id of the opening its page was drawn for ({@see OpenedLink::FIELD}). Where that is not
 * the opening of the set-up or reset link open in this browser now, another link landed after the page was
 * drawn, and nothing is sent: the browser goes to the page of the link that is open, which names it (SEC-32,
 * S-13).
 */
#[RespondsWith(PageReason::SignInSecret)]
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
     * @param  Request  $request  The form, with the field `password` and the opening's id.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $open = $this->pages->opened();
        $posted = FormInput::text($request, OpenedLink::FIELD);
        if ($open === null || ! $open->setsPassword() || ! $open->isOpening($posted)) {
            return $this->pages->sentForAnotherOpening();
        }
        $password = $request->request->get('password');
        $set = $this->api->setPasswordFromLink(new SetPasswordFromLinkRequest(is_string($password) ? $password : '', $posted, ChallengePages::answer($request)));
        if ($set instanceof Refusal) {
            return $this->pages->refused($set, 'setPasswordFromLink', LinkPaths::NEW_PASSWORD);
        }

        return $this->pages->next($set);
    }
}
