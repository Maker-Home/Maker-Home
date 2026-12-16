<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\OpenSignInLinkRequest;
use App\ApiClient\Refusal;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /sign-in/link?secret=…`: where every emailed link of the server's sign-in pages lands
 * (docs/design.md API-13, SEC-14, SEC-20, SEC-32, MEM-21, D199). With a secret in its query it draws no
 * page, whatever happens. With none, it is the page of the sign-in link open in this browser, or the page
 * that says the link does not work ({@see ShowEmailedLink}). The secret is passed on once, in the body of
 * `openSignInLink`, and the browser is sent on at once to a page whose address holds none, the page of the
 * link's type ({@see LinkPaths::pageOf()}): this address with no query, the press page, for a sign-in link;
 * for a set-up or reset link the second factor's step where the server asks it first, else the new
 * password; and the page that confirms a new sign-in address, undoes a change of it or confirms an address
 * for messages. A type of link a newer server may send and this frontend does not know is said not to work
 * here. A refusal, and a call that fails, are kept for this address with no query, which draws them on the
 * page that says the link does not work; a failure is reported as any other is. Opening a link never acts
 * (S-13), and each opening has the id of its own the server answered, which the next page's form carries
 * back ({@see OpenedLink}).
 *
 * The server is asked only for a browser that marks the request as a page it navigates to (Sec-Fetch-Dest
 * of `document`, where the browser sends one), so a picture or a script another site points at the address
 * opens nothing for a stranger (SEC-7, SEC-55).
 *
 * The address with the secret is kept nowhere: the session does not keep it as the previous address
 * (App\Http\Middleware\StartBrowserSession), the query is never passed on, and the answer carries
 * `no-store` and sends no referrer (App\Http\Middleware\ContentSecurityHeaders). It stands outside the
 * signed-in door, since the browser that opens a link is often signed in as nobody.
 */
final readonly class OpenLink
{
    /** The query field the link carries its secret in. */
    private const string SECRET = 'secret';

    /** The header in which a browser says what a request is for. */
    private const string FETCH_DEST = 'Sec-Fetch-Dest';

    /**
     * @param  ApiClient  $api  The API.
     * @param  LinkPages  $pages  What the link's pages keep, and where a refusal leads.
     * @param  ExceptionHandler  $failures  Where a call that failed is reported.
     * @param  ShowEmailedLink  $page  This address with no secret: the page of the sign-in link open here.
     */
    public function __construct(
        private ApiClient $api,
        private LinkPages $pages,
        private ExceptionHandler $failures,
        private ShowEmailedLink $page,
    ) {}

    /**
     * Open the link and go on, or, with no secret in the query, draw the page of the link open here.
     *
     * @param  Request  $request  The landing, with the secret in its query.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        if (! $request->query->has(self::SECRET)) {
            return ($this->page)();
        }
        $destination = $request->headers->get(self::FETCH_DEST);
        if ($destination !== null && $destination !== 'document') {
            return self::unstored(new RedirectResponse(LinkPaths::LANDING, 303));
        }
        $secret = $request->query->get(self::SECRET);
        if (! is_string($secret) || $secret === '') {
            $this->pages->forget();

            return self::unstored(new RedirectResponse(LinkPaths::LANDING, 303));
        }
        try {
            $opened = $this->api->openSignInLink(new OpenSignInLinkRequest($secret));
        } catch (\Throwable $failure) {
            $this->failures->report($failure);

            return self::unstored($this->pages->landingFailed());
        }
        if ($opened instanceof Refusal) {
            return self::unstored($this->pages->landingRefused($opened));
        }
        $link = OpenedLink::of($opened);
        $this->pages->keep($link);
        $next = $link->setsPassword() && $opened->secondFactorFirst ? LinkPaths::SECOND_FACTOR_FOR_LINK : LinkPaths::pageOf($link->type) ?? LinkPaths::LANDING;

        return self::unstored(new RedirectResponse($next, 303));
    }

    /**
     * The answer, marked so that nothing between keeps it.
     *
     * @param  RedirectResponse  $response  The answer.
     */
    private static function unstored(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
