<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Support\FrontendWiring;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /signOut/notFinished`: the page after a sign-out whose sign-in session could not be ended
 * (docs/design.md SEC-21). This browser is signed out of the frontend, but is still signed in at the
 * server's sign-in pages, so the next press of Sign in there would be the same person again. The page
 * says so and leads to the sign-in pages' own sign-out, which ends that session. It names nobody and
 * reads nothing from the API, so anyone may open it.
 */
final readonly class ShowSignOutNotFinished
{
    /** The sign-in pages' own sign-out, under their address. */
    public const string SERVER_PATH = '/signIn/signOut';

    /**
     * @param  FrontendWiring  $wiring  The sign-in pages' address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private FrontendWiring $wiring,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('signIn.signOutNotFinished', [
            'serverSignOut' => $this->wiring->signInUrl().self::SERVER_PATH,
        ])->render());
    }
}
