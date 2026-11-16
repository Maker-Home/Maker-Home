<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/photo/edit`: the form that adds or replaces the person's photo (docs/design.md
 * MEM-13, DIR-1), a form's own page, which the profile opens in a modal over itself: one field that
 * chooses a picture, and one button. It asks the API nothing: the profile shows the photo there is.
 */
final readonly class ShowPhotoForm
{
    /** The page's title. */
    public const string TITLE = 'Your photo';

    /**
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        return new Response($this->views->make('portal.profile.photo', [
            'action' => $this->urls->route('portal.profile.photo.set'),
            'back' => $this->urls->route('portal.profile'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }
}
