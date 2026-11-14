<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /signOut/notFinished`: the page after a sign-out the server could not be told of (docs/design.md
 * SEC-21). This browser is signed out here, and has forgotten the handle that named its sign-in at the
 * server, so nothing signs it back in. The sign-in there lasts until it ends by itself or the person ends
 * it from another browser. The page says so. It names nobody and reads nothing from the API, so anyone
 * may open it.
 */
final readonly class ShowSignOutNotFinished
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('signIn.signOutNotFinished')->render());
    }
}
