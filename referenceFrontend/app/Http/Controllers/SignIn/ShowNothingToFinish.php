<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /sign-in/return`: the return address the frontend is registered with as a client, which a code is
 * asked for and exchanged with, and which no browser is sent to any more (docs/design.md API-14, D199).
 * A browser that arrives here anyway is shown a plain page with the way to sign in. It reads nothing from
 * the query and the API.
 */
final readonly class ShowNothingToFinish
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
        return new Response($this->views->make('signIn.nothingToFinish')->render());
    }
}
