<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\SignInPages\SignInFlows;
use App\Support\SignInPages\LinkOpened;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;

/**
 * Where a link the sign-in pages sent arrives (docs/design.md SEC-20, SEC-32, R191): opening it never
 * acts. The link's secret is in the query string, never in the path.
 *
 * A link that still works is kept in the browser's session by its public id, and the browser is sent on
 * to the page of its type, whose address carries no secret; that page says what is about to happen, and
 * acts only when it is pressed. A link that does not work, whether it was never given, has been used or
 * has run out, is answered with one page that says so, the same for each. Opening is the flow's
 * ({@see SignInFlows::openLink()}), which a first-party frontend's operation runs too.
 */
final readonly class LinkPage extends SignInPageController
{
    /**
     * @param  Factory  $views  Draws the pages.
     * @param  Redirector  $redirect  Sends the browser on.
     * @param  SignInFlows  $flows  Opens the link.
     */
    public function __construct(
        Factory $views,
        Redirector $redirect,
        private SignInFlows $flows,
    ) {
        parent::__construct($views, $redirect);
    }

    /**
     * Open a link.
     *
     * @param  Request  $request  The request, with the browser's session, and the link's secret in its
     *                            query string.
     */
    public function open(Request $request): RedirectResponse
    {
        $secret = $request->query(SignInPagesAddresses::LINK_SECRET);
        $opened = $this->flows->openLink($request, is_string($secret) ? $secret : '');

        return $this->onTo($opened instanceof LinkOpened ? $opened->next : SignInPagesAddresses::LINK_NOT_WORKING);
    }

    /**
     * The page that says a link does not work.
     */
    public function notWorking(): Response
    {
        return $this->page('signIn.linkNotWorking');
    }
}
