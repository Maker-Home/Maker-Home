<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Shell;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/offline`: the generic page the service worker keeps and shows when the installed portal
 * opens with no network (docs/design.md POR-3). It holds no personal data and reads nothing from the API:
 * the person's name and last known standing, with how long ago it was checked, are filled in on the phone
 * by the portal's script from what it kept at the last visit to the home page, and a banner says the
 * portal is offline. Every link is greyed out, since each needs the network, and the page carries no
 * form. The worker fetches it with no cookie, so what it keeps was never an answer to a signed-in request.
 */
final readonly class ShowOffline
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
        return new Response($this->views->make('portal.shell.offline')->render());
    }
}
