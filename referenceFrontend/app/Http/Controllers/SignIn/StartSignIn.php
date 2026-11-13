<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /signIn`: start a sign-in and send the browser to the server's authorization address
 * (docs/design.md API-14, step 1). `returnTo` is the frontend's page to come back to.
 */
final readonly class StartSignIn
{
    /**
     * @param  SignInFlow  $signIn  The sign-in round trip.
     * @param  UrlGenerator  $urls  The frontend's return address.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send the browser to sign in.
     *
     * @param  Request  $request  The request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $returnTo = $request->query('returnTo');

        return new RedirectResponse($this->signIn->start(
            $this->urls->route('signIn.return'),
            is_string($returnTo) ? $returnTo : '/',
        ));
    }
}
