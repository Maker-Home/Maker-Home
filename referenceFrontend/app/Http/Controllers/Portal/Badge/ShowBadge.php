<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Badge;

use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/badge`: the badge page, the one page the service worker keeps. It answers it from its store
 * first, and in place of any page of the portal opened with no network, so the installed portal opens as
 * the badge with no network and after the sign-in has run out (docs/design.md section 10.3, ACC-28, POR-3,
 * POR-4). It opens no session, sets no cookie and holds nothing of a person:
 * the badge's script draws the code on the phone from the key the phone holds, and fills in the name
 * from the badge's own record there. It reads nothing from the API but the organization's name, which the
 * page shell shows.
 */
final readonly class ShowBadge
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
        return new Response($this->views->make('portal.badge.show')->render());
    }
}
