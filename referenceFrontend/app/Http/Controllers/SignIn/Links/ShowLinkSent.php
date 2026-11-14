<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn\Links;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /signIn/linkSent`: what every request for a link is told, whether or not the address is on file
 * (docs/design.md SEC-16): one sentence, which says what to do next and names no address.
 */
final readonly class ShowLinkSent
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
        return new Response($this->views->make('signIn.links.linkSent')->render());
    }
}
