<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The admin screens' home page. Each admin screen of a later package adds its own entry to the menu
 * (App\Support\Admin\AdminMenu).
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
        return $this->views->make('admin.home');
    }
}
