<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInRefusal;
use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /sign-in/finish`: finish the sign-in of a browser the server says is signed in, with no page of its
 * own (docs/design.md API-14, D199). The link's pages and the second factor's step send the browser here
 * once a step answers that it is signed in. The one-time code is asked for and exchanged, and the browser
 * goes to the page kept under `signIn.returnTo`, or to set up a second factor first. A browser that is not
 * signed in at the server is shown the sign-in form, and so is one that holds no handle, for which the
 * server is asked nothing, since nothing can wait there for it; anything else that keeps the sign-in
 * from finishing is the plain page that says so. It has no limit of its own: the server's limits,
 * counted by the browser's address, are complete (SEC-55, R109). Every address it sends the browser to
 * is a path, so no Host the request named reaches it.
 */
final readonly class CompleteSignIn
{
    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  UrlGenerator  $urls  The form's path.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Finish the sign-in.
     */
    public function __invoke(): RedirectResponse|Response
    {
        $finished = $this->signIn->finish();
        if (is_string($finished)) {
            return new RedirectResponse($finished, 303);
        }
        if ($finished === SignInRefusal::NotSignedIn) {
            return new RedirectResponse($this->urls->route('signIn.start', [], false), 303);
        }

        return SignInWithPassword::refused($this->views, $finished);
    }
}
