<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/privatePhoto/edit`: the form that adds or replaces a person's
 * private photo (docs/design.md MEM-13, MEM-18, setPersonPrivatePhoto), opened in a modal from the
 * Private photo card of the person's page. The card offers it to a caller who may set the photo, draws it
 * disabled for one who may not, and the API says the rest when the photo is sent. The person is read for
 * the version tag the form carries ({@see RecordTags}), since the photo is the person's.
 */
final readonly class ShowPrivatePhotoForm
{
    /** The page's title. */
    public const string TITLE = 'Private photo';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }

        return new Response($this->views->make('admin.people.privatePhoto', [
            'back' => $this->urls->route('admin.people.show', ['personId' => $personId]),
            'action' => $this->urls->route('admin.people.privatePhoto.set', ['personId' => $personId]),
            'etag' => RecordTags::forForm($request, SetPrivatePhoto::FORM, $person->etag),
        ])->render());
    }
}
