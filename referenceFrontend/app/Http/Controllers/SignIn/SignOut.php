<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * `POST /signOut`: sign this browser out at the server and forget its session here, then go to the
 * public home page (docs/design.md SEC-21). The server is asked every time, whether or not anyone is
 * signed in here. It is a form, so the forgery check stands in front of it. Where the server could not
 * be told, the browser goes instead to the page that says so ({@see ShowSignOutNotFinished}); the
 * browser's handle is forgotten then, so it is not signed back in by itself.
 */
final readonly class SignOut
{
    /**
     * @param  SignInFlow  $signIn  The sign-in.
     * @param  UrlGenerator  $urls  The home page's address.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
    ) {}

    /**
     * Sign out.
     */
    public function __invoke(): RedirectResponse
    {
        if (! $this->signIn->signOut()) {
            return new RedirectResponse($this->urls->route('signOut.notFinished'), 303);
        }

        return new RedirectResponse($this->urls->route('public.home'));
    }
}
