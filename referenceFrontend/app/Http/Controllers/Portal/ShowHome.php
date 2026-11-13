<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The portal's home page, for a signed-in member, made for a phone first (docs/design.md section 12).
 */
final readonly class ShowHome
{
    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page.
     */
    public function __invoke(): View
    {
        return $this->views->make('portal.home');
    }
}
