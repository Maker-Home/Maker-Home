<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\Public\MembersOnly;
use App\Services\SignIn\SignedInSession;
use App\Services\SignIn\SignInFlow;
use App\Support\Admin\Face;
use App\Support\LocalPath;
use App\Support\QuietReadStop;
use Closure;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The portal's and the admin screens' door: a browser with nobody signed in here is sent to the sign-in
 * form, which brings the person back to the page they asked for. Its alias is `signedIn`. Whether the
 * person may see an admin screen is the API's answer, asked by the screen (docs/design.md PRM-11).
 *
 * The silent finish (D199): a browser that holds a handle may still be signed in at the server, as after
 * the frontend's own session ran out. For a page that is read (GET or HEAD), the sign-in is finished once
 * here and the browser sent on to the page, now signed in, or to set up a second factor first. A browser
 * that signed out holds no handle of a live sign-in: the sign-out signed its handle out at the server or
 * forgot it. A handle the server has answered as not signed in is not asked about again
 * ({@see SignInFlow::mayFinishSilently()}), so a visitor's pages spend nothing of the server's limits. A form sent with nobody signed in here is never finished silently: it goes to the form,
 * which brings the person back to the page the form was on, since the form's own address takes no GET:
 * the path of the page the browser says it came from, where that is a path on the frontend, and
 * otherwise the home of the face the form belongs to. The address it sends the browser to is a path, so
 * no Host the request named reaches it.
 *
 * A part of a page reading itself again ({@see StartBrowserSession::isQuietRead()}) with nobody signed in
 * here is answered as a read that stopped ({@see QuietReadStop}): no silent finish is tried and no
 * sign-in page is given, since no person asked for the read (docs/design.md SEC-21).
 *
 * A route whose pages are for members names the option {@see self::FOR_MEMBERS}. There a page read by a
 * browser the silent finish did not sign in is answered, with status 200, by the page that offers joining
 * and the sign-in that comes back to it ({@see MembersOnly}, docs/design.md POR-18), in place of the
 * sending on to the sign-in form. A form sent there is sent on as anywhere else.
 */
final readonly class RequireSignIn
{
    /** The middleware's alias in a route file. */
    public const string ALIAS = 'signedIn';

    /** The option that names a route's pages as for members: `signedIn:forMembers`. */
    public const string FOR_MEMBERS = 'forMembers';

    /**
     * @param  SignedInSession  $session  Whether a person is signed in.
     * @param  SignInFlow  $signIn  The silent finish.
     * @param  UrlGenerator  $urls  The sign-in form's path.
     * @param  MembersOnly  $membersOnly  The page for a visitor where the pages are for members.
     */
    public function __construct(
        private SignedInSession $session,
        private SignInFlow $signIn,
        private UrlGenerator $urls,
        private MembersOnly $membersOnly,
    ) {}

    /**
     * Let a signed-in person through, stop a part's own read, finish a sign-in the server still holds,
     * show a visitor a page for members the way to join or sign in, and send anyone else to sign in.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  ...$options  The route's options: {@see self::FOR_MEMBERS} where its pages are for members.
     */
    public function handle(Request $request, Closure $next, string ...$options): Response
    {
        if ($this->session->isSignedIn()) {
            return $next($request);
        }
        if (StartBrowserSession::isQuietRead($request)) {
            return QuietReadStop::answer();
        }
        $asked = $request->isMethodSafe() ? $request->getRequestUri() : $this->formsPage($request);
        if ($request->isMethodSafe() && $this->signIn->mayFinishSilently()) {
            $this->signIn->keepReturnTo($asked);
            $finished = $this->signIn->finish();
            if (is_string($finished)) {
                return new RedirectResponse($finished, 303);
            }
        }

        if ($request->isMethodSafe() && in_array(self::FOR_MEMBERS, $options, true)) {
            return $this->membersOnly->answer($asked);
        }

        return new RedirectResponse($this->urls->route('signIn.start', ['returnTo' => $asked], false));
    }

    /**
     * The page a form was sent from, to come back to once signed in.
     *
     * @param  Request  $request  The form's request.
     */
    private function formsPage(Request $request): string
    {
        $from = parse_url((string) $request->headers->get('Referer'), PHP_URL_PATH);
        if (is_string($from) && LocalPath::is($from)) {
            return $from;
        }

        return $this->urls->route(Face::of($request->getPathInfo())->homeRoute(), [], false);
    }
}
