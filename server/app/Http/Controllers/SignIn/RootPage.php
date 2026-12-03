<?php

declare(strict_types=1);

namespace App\Http\Controllers\SignIn;

use App\Services\SignInPages\FrontendHome;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * The server's root, `/` (docs/design.md API-13): a person does not use a service through its API, so a
 * browser given the server's host name is sent on, with a 303, to the first-party frontend's home
 * ({@see FrontendHome}), the earliest registered where there are more. While none is registered it is
 * not found, answered by the pages' own page. It opens no browser session, sets no cookie and keeps
 * nothing, so nothing between keeps the answer and no address is remembered as the previous one.
 */
final readonly class RootPage
{
    /**
     * @param  FrontendHome  $home  The first-party frontend's home.
     */
    public function __construct(private FrontendHome $home) {}

    /**
     * Send the browser on.
     */
    public function __invoke(): RedirectResponse|Response
    {
        $home = $this->home->address();
        if ($home === null) {
            return new Response('', 404);
        }

        return new RedirectResponse($home, 303, ['Cache-Control' => 'no-store']);
    }
}
