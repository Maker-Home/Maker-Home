<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use App\Support\Api\ShownRefusal;
use App\Support\Kit\ComponentSamples;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Response;

/**
 * The component page: each part of the Tabler kit the frontend uses, and each part of the frontend's
 * own kit (resources/views/components), with the frontend's own stylesheet over it (docs/design.md
 * D168). It is served in the local and testing environments only (routes/web/kit.php), in the layout of
 * each face, so each face's navigation is there too, without a sign-in. The browser tests check it for
 * accessibility, at 360 pixels wide and under the content security policy, which is how the kit is shown
 * to meet the project's needs. Each part is drawn with sample words (ComponentSamples), in each of its
 * states; the shell itself is shown in each area by ShowComponentShell.
 */
final readonly class ShowComponents
{
    /** The faces whose layout the page can be shown in, besides the public one. */
    public const array FACES = ['portal', 'admin'];

    /**
     * @param  Factory  $views  Blade.
     * @param  ComponentSamples  $samples  The sample words.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     */
    public function __construct(
        private Factory $views,
        private ComponentSamples $samples,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page in one face's layout.
     *
     * @param  ?string  $face  `portal` or `admin`; null for the public face.
     */
    public function __invoke(?string $face = null): View|Response
    {
        $currency = $this->samples->currency();
        if ($currency instanceof ShownRefusal) {
            return new Response($this->views->make('errors.5xx')->render(), Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->views->make('kit.components', [
            'face' => $face ?? 'public',
            'refusal' => $this->samples->refusal(),
            'today' => $this->samples->today(),
            'events' => $this->samples->events($this->urls->route('kit.components', [], false)),
            'busyTimes' => $this->samples->busyTimes(),
            'items' => $this->samples->items($currency),
            'itemPicture' => $this->samples->itemPicture(),
        ]);
    }
}
