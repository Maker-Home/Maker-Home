<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/onboarding/{personId}/privatePhoto/edit`: the private photo, step 3 of onboarding
 * (docs/design.md MEM-22, MEM-13, MEM-18, setPersonPrivatePhoto), a form's own page that the person's
 * page opens in the modal. It reads nothing: the step offers it to a caller who may set the photo, draws
 * it disabled for one who may not, and the API says the rest when the photo is sent.
 */
final readonly class ShowPrivatePhoto
{
    /** The page's title. */
    public const string TITLE = 'Private photo';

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
     * @param  Request  $request  The request, whose address says where the person's page was opened from.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        return new Response($this->views->make('portal.onboarding.privatePhoto', [
            'title' => self::TITLE,
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'action' => $this->urls->route('portal.onboarding.privatePhoto.set', ['personId' => $personId, ...OnboardingFrom::query($request)]),
        ])->render());
    }
}
