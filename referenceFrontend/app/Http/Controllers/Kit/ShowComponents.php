<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components`: the overview of Frontend components (docs/design.md ADM-20, D168), the kit's parts
 * organized in groups by the job of the page a part serves (App\Enums\KitGroup), each group a card that
 * lists its parts with one line and a link to the part on the group's page (ShowComponentGroup), then the
 * theme's elements. It is drawn in the reference's own layout (<x-layouts.reference>), whose menu leads to
 * every group, sample page and shell, and is served on every site (routes/web/kit.php), without a sign-in.
 * The browser tests check it and each group's page for accessibility, at 360 pixels wide and under the
 * content security policy, which is how the kit is shown to meet the project's needs. The shell itself is
 * shown in each area by ShowComponentShell.
 */
final readonly class ShowComponents
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        return $this->views->make('kit.components');
    }
}
