<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Enums\SignInRefusal;
use App\Services\SignIn\SignInFlow;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /signIn/return`: the frontend's registered return address, where the server sends the browser
 * back with a code and the state (docs/design.md API-14, steps 3 and 4). A sign-in that finishes goes
 * to the page the person asked for; one that is refused shows why, with a way to sign in again, and one
 * the server's limit held back is a plain page with status 429. It has no limit of its own: the
 * server's limit at the token address, counted by the browser's address, is complete (SEC-55, R109).
 */
final readonly class CompleteSignIn
{
    /**
     * @param  SignInFlow  $signIn  The sign-in round trip.
     * @param  UrlGenerator  $urls  The frontend's return address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private SignInFlow $signIn,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Finish the sign-in.
     *
     * @param  Request  $request  The request, with the code and the state in its query.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $result = $this->signIn->complete($this->urls->route('signIn.return'), $request->query());
        if (is_string($result)) {
            return new RedirectResponse($result);
        }

        return new Response(
            $this->views->make('signIn.refused', ['refusal' => $result])->render(),
            match ($result) {
                SignInRefusal::Unavailable => 503,
                SignInRefusal::OverLimit => 429,
                default => 400,
            },
        );
    }
}
