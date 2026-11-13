<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The public home page, the first page of the public face. Each public page a later package adds is a
 * route of its own.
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
        return $this->views->make('public.home');
    }
}
