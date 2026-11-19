<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/orientationPhoto/edit`: the orientation photo, step 3 of onboarding
 * (docs/design.md MEM-22, MEM-13, MEM-18, setPersonOrientationPhoto), a form's own page that the person's
 * page opens in the modal. It reads nothing: the step offers it to a caller who may set the photo, draws
 * it disabled for one who may not, and the API says the rest when the photo is sent.
 */
final readonly class ShowOrientationPhoto
{
    /** The page's title. */
    public const string TITLE = 'Orientation photo';

    /**
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        return new Response($this->views->make('portal.onboarding.orientationPhoto', [
            'title' => self::TITLE,
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId]),
            'action' => $this->urls->route('portal.onboarding.orientationPhoto.set', ['personId' => $personId]),
        ])->render());
    }
}
