<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Enums\PageArea;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The component pages' overview drawn in the kit's own shell, in one area (/components/shell/public,
 * member or admin): the header with the brand, the menu with its groups, the switch and the account menu,
 * all with sample words, around the overview of the kit's groups (ShowComponents). So the shell can be
 * seen, and held by the browser tests to the accessibility check, 360 pixels and the policy, at every
 * width and in every area, without a sign-in and before any layout is built on it. It is served where the
 * component pages are, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowComponentShell
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Factory $views,
    ) {}

    /**
     * The page in one area's shell.
     *
     * @param  string  $area  `public`, `member` or `admin` (App\Enums\PageArea), as the route allows.
     */
    public function __invoke(string $area): View
    {
        return $this->views->make('kit.shell', [
            'area' => PageArea::from($area),
        ]);
    }
}
