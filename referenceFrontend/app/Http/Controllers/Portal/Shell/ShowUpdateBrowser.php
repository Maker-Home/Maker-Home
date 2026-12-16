<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Shell;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/update-browser`: the plain page a browser is sent to when it lacks what the kit's pages need
 * (docs/design.md section 5.4, POR-1), which says to update the browser, as D99 has it for the badge. The
 * portal's script finds the lack and sends the browser here; the page loads no script of its own, so it is
 * never sent on again, and it is answered to anyone.
 */
final readonly class ShowUpdateBrowser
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
        return new Response($this->views->make('portal.shell.updateBrowser')->render());
    }
}
