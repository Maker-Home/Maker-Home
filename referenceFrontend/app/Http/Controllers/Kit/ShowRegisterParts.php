<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Admin\Face;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;

/**
 * `GET /components/register` and `GET /components/register/{face}`: the registration panel
 * (<x-feature::sessions.register>) with sample words, in the layout of one face (kit/registerParts.blade.php).
 *
 * Its member's side is the frontend's own sign-in, which comes back to this page in the face it was drawn in. Its
 * way back leads to Frontend components. The page calls no API but the reads every page makes. It is served where
 * the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowRegisterParts
{
    /** The faces whose layout the page can be shown in, besides the public one. */
    public const array FACES = ['portal', 'admin'];

    /**
     * @param  Factory  $views  Blade.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page in one face's layout.
     *
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     */
    public function __invoke(?string $face = null): View
    {
        return $this->views->make('kit.register', [
            'face' => Face::from($face ?? Face::Public->value),
            'components' => $this->urls->route('kit.components', [], false),
        ]);
    }
}
