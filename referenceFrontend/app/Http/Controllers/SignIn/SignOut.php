<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * `POST /signOut`: end the person's sign-in session and forget this browser's session, then go to the
 * public home page. It is a form, so the forgery check stands in front of it.
 */
final readonly class SignOut
{
    /**
     * @param  SignInFlow  $signIn  The sign-in round trip.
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
        $this->signIn->signOut();

        return new RedirectResponse($this->urls->route('public.home'));
    }
}
