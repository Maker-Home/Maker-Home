<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * The component page: each part of the Tabler kit the frontend uses, with the frontend's own
 * stylesheet over it (docs/design.md D168). It is served in the local and testing environments only
 * (routes/web/kit.php), in the layout of each face, so each face's navigation is there too, without
 * a sign-in. The browser tests check it for accessibility, at 360 pixels wide and under
 * the content security policy, which is how the kit is shown to meet the project's needs.
 */
final readonly class ShowComponents
{
    /** The faces whose layout the page can be shown in, besides the public one. */
    public const array FACES = ['portal', 'admin'];

    /**
     * @param  Factory  $views  Blade.
     */
    public function __construct(private Factory $views) {}

    /**
     * The page in one face's layout, with a refusal of the kind the API gives, to show how one is drawn.
     *
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     */
    public function __invoke(?string $face = null): View
    {
        return $this->views->make('kit.components', [
            'face' => $face ?? 'public',
            'refusal' => new ShownRefusal('malformed', 'Some of what was entered needs another look.', ['email' => 'This is not an email address.']),
        ]);
    }
}
