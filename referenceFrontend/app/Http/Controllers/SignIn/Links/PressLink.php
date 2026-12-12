<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\PressSignInLinkRequest;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\SignIn\LinkPages;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /signIn/emailedLink`: press the sign-in link this browser opened (docs/design.md SEC-20, SEC-32,
 * R96), by `pressSignInLink`, which names the opening the form carried: the server's session for this
 * browser knows the link, and refuses a press that names another opening than the one it holds
 * (`anotherLinkOpened`), which comes back to the press page in its words.
 * Signed in, the browser goes on to the finish of a sign-in; with a second factor to give, to its step
 * for the link. A link that does not work leads to the page that says so; any other refusal comes back
 * to the press page in the API's words. A second press moments later is the server's to answer as the
 * first.
 *
 * The form carries the id of the opening its page was drawn for ({@see OpenedLink::FIELD}). Where that is
 * not the opening of the link open in this browser now, another link landed after the page was drawn,
 * and nothing is sent: the browser goes to the page of the link that is open, which names it (SEC-32,
 * S-13).
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class PressLink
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
     * Press it.
     *
     * @param  Request  $request  The form, with the opening's id.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $open = $this->pages->opened();
        $posted = FormInput::text($request, OpenedLink::FIELD);
        if ($open === null || ! $open->signsIn() || ! $open->isOpening($posted)) {
            return $this->pages->sentForAnotherOpening();
        }
        $pressed = $this->api->pressSignInLink(new PressSignInLinkRequest($posted));
        if ($pressed instanceof Refusal) {
            return $this->pages->refused($pressed, 'pressSignInLink', LinkPaths::EMAILED_LINK);
        }

        return $this->pages->next($pressed);
    }
}
