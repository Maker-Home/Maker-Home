<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/orientationPhoto/edit`: the form that adds or replaces a person's
 * orientation photo (docs/design.md MEM-13, MEM-18, setPersonOrientationPhoto), opened in a modal from the
 * Orientation photo card of the person's page. It reads nothing: the card offers it to a caller who may
 * set the photo, draws it disabled for one who may not, and the API says the rest when the photo is sent.
 */
final readonly class ShowOrientationPhotoForm
{
    /** The page's title. */
    public const string TITLE = 'Orientation photo';

    /** What the card's Replace and Add a photo say where the caller may not set the photo. */
    public const string NO_PERMISSION = 'You do not have permission for this.';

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
        return new Response($this->views->make('admin.people.orientationPhoto', [
            'back' => $this->urls->route('admin.people.show', ['personId' => $personId]),
            'action' => $this->urls->route('admin.people.orientationPhoto.set', ['personId' => $personId]),
        ])->render());
    }
}
