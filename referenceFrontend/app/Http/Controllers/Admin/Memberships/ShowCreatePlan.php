<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /admin/plans/new`: the form for a new plan (docs/design.md MEM-3). Whether the person may make
 * one is the API's answer when the form is sent.
 */
final readonly class ShowCreatePlan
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
        return $this->views->make('admin.memberships.planCreate');
    }
}
