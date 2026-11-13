<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /admin/people/new`: the form for a new person, with no sign-in (docs/design.md MEM-1, MEM-20).
 * Whether the person may make one is the API's answer when the form is sent.
 */
final readonly class ShowCreatePerson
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
        return $this->views->make('admin.people.create');
    }
}
