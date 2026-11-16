<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Directory;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\Refusal;
use App\Services\Portal\PortalAnswers;
use App\Support\Portal\PictureData;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/directory/{personId}`: one person's entry in the member directory (docs/design.md POR-14,
 * DIR-1): their name and what they chose to show, and nothing else (`readDirectoryEntry`), with their
 * photo where they chose to show it (`readDirectoryPhoto`, asked only then, and drawn into the page).
 * One call, two with a photo. A person the directory does not show is not found, in the API's words, the
 * same whatever the reason.
 */
final readonly class ShowDirectoryEntry
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  UrlGenerator  $urls  The directory.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $personId  The person.
     */
    public function __invoke(string $personId): Response
    {
        $entry = $this->api->readDirectoryEntry($personId);
        if ($entry instanceof Refusal) {
            return $this->answers->refusedPage($entry, 'readDirectoryEntry', ShowDirectory::TITLE);
        }
        $photo = $entry->hasPhoto ? $this->api->readDirectoryPhoto($personId) : null;

        return new Response($this->views->make('portal.directory.entry', [
            'entry' => $entry,
            'photo' => $photo instanceof FileAnswer ? PictureData::of($photo) : null,
            'back' => $this->urls->route('portal.directory'),
        ])->render());
    }
}
