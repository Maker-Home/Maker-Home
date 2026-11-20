<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/privatePhoto/edit`: the form that adds or replaces a person's
 * private photo (docs/design.md MEM-13, MEM-18, setPersonPrivatePhoto), opened in a modal from the
 * Private photo card of the person's page. It reads nothing: the card offers it to a caller who may
 * set the photo, draws it disabled for one who may not, and the API says the rest when the photo is sent.
 */
final readonly class ShowPrivatePhotoForm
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
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(string $personId): Response
    {
        return new Response($this->views->make('admin.people.privatePhoto', [
            'back' => $this->urls->route('admin.people.show', ['personId' => $personId]),
            'action' => $this->urls->route('admin.people.privatePhoto.set', ['personId' => $personId]),
        ])->render());
    }
}
