<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\LinkPaths;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `POST /signIn/emailedLink`: press the sign-in link this browser opened (docs/design.md SEC-20, SEC-32,
 * R96), by `pressSignInLink`, which sends nothing: the server's session for this browser knows the link.
 * Signed in, the browser goes on to the finish of a sign-in; with a second factor to give, to its step
 * for the link. A link that does not work leads to the page that says so; any other refusal comes back
 * to the press page in the API's words. A second press moments later is the server's to answer as the
 * first.
 */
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
     */
    public function __invoke(): RedirectResponse|Response
    {
        $pressed = $this->api->pressSignInLink();
        if ($pressed instanceof Refusal) {
            return $this->pages->refused($pressed, 'pressSignInLink', LinkPaths::EMAILED_LINK);
        }

        return $this->pages->next($pressed);
    }
}
