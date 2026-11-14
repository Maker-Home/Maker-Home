<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use App\ApiClient\ApiClient;
use App\ApiClient\FrontendLinkKind;
use App\ApiClient\OpenSignInLinkRequest;
use App\ApiClient\Refusal;
use App\Services\SignIn\LinkPages;
use App\Support\SignIn\LinkPaths;
use App\Support\SignIn\OpenedLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /signIn/link?secret=…`: where an emailed sign-in link or reset link lands (docs/design.md SEC-20,
 * SEC-32, D199). It draws no page. The secret is passed on once, in the body of `openSignInLink`, and the
 * browser is sent on at once to a page whose address holds none: the press page for a sign-in link, and
 * for a reset link the second factor's step where the server asks it first, else the new password; a
 * kind of link a newer server may send and this frontend does not know is said not to work here.
 * Opening a link never acts (S-13).
 *
 * The address with the secret is kept nowhere: the session does not keep it as the previous address
 * (App\Http\Middleware\StartBrowserSession), the query is never passed on, and the answer carries
 * `no-store` and sends no referrer (App\Http\Middleware\ContentSecurityHeaders). It stands outside the
 * signed-in door, since the browser that opens a link is often signed in as nobody.
 */
final readonly class OpenLink
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  LinkPages  $pages  What the link's pages keep, and where a refusal leads.
     */
    public function __construct(
        private ApiClient $api,
        private LinkPages $pages,
    ) {}

    /**
     * Open the link and go on.
     *
     * @param  Request  $request  The landing, with the secret in its query.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $secret = $request->query->get('secret');
        if (! is_string($secret) || $secret === '') {
            $this->pages->forget();

            return self::unstored(new RedirectResponse(LinkPaths::LINK_NOT_WORKING, 303));
        }
        $opened = $this->api->openSignInLink(new OpenSignInLinkRequest($secret));
        if ($opened instanceof Refusal) {
            return self::unstored($this->pages->refused($opened, 'openSignInLink', LinkPaths::LINK_NOT_WORKING));
        }
        $this->pages->keep(OpenedLink::of($opened));
        $next = match ($opened->kind) {
            FrontendLinkKind::SignIn => LinkPaths::EMAILED_LINK,
            FrontendLinkKind::PasswordReset => $opened->secondFactorFirst ? LinkPaths::SECOND_FACTOR_FOR_LINK : LinkPaths::NEW_PASSWORD,
            default => LinkPaths::LINK_NOT_WORKING,
        };

        return self::unstored(new RedirectResponse($next, 303));
    }

    /**
     * The answer, marked so that nothing between keeps it.
     *
     * @param  RedirectResponse|Response  $answer  The answer.
     */
    private static function unstored(RedirectResponse|Response $answer): RedirectResponse|Response
    {
        $answer->headers->set('Cache-Control', 'no-store');

        return $answer;
    }
}
