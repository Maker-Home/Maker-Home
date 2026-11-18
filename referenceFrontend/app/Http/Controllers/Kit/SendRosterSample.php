<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;

/**
 * `POST`, `PUT`, `PATCH` or `DELETE /components/roster/sample`: a sample row's form sent, from the roster's parts
 * (ShowRosterParts), or, as a `GET`, a sample row's Check ID or Photo followed. It keeps nothing and calls nothing, and sends the browser back to the page, so a
 * row's buttons can be pressed with script off. It is served where the component page is, and nowhere
 * else (routes/web/kit.php).
 */
final readonly class SendRosterSample
{
    /**
     * @param  UrlGenerator  $urls  The roster's parts.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * Send the browser back to the page.
     */
    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse($this->urls->route('kit.roster'), 303);
    }
}
