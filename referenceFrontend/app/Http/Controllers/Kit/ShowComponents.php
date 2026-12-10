<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Admin\Face;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The component pages' overview (docs/design.md ADM-20, D168): the kit's parts organized in groups by the
 * job of the page a part serves (App\Enums\KitGroup), each group a card that lists its parts with one line
 * and a link to the part on the group's page (ShowComponentGroup), under a card that says how a part is
 * chosen. It is served on every site (routes/web/kit.php), in the layout of each face, so each face's
 * navigation is there too, without a sign-in. The browser tests check it and each group's page for
 * accessibility, at 360 pixels wide and under the content security policy, which is how the kit is shown
 * to meet the project's needs. The shell itself is shown in each area by ShowComponentShell.
 */
final readonly class ShowComponents
{
    /** The faces whose layout the page can be shown in, besides the public one. */
    public const array FACES = ['portal', 'admin'];

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Factory $views,
    ) {}

    /**
     * The page in one face's layout.
     *
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     */
    public function __invoke(?string $face = null): View
    {
        return $this->views->make('kit.components', [
            'face' => Face::from($face ?? Face::Public->value),
        ]);
    }
}
