<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WebsiteDirectory;

use App\Models\People\Person;
use App\Services\People\PersonPhotos;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read the photo of a person in the website directory, as the file (docs/design.md DIR-1, SEC-17, SEC-62):
 * only where the website directory shows the person and they chose to show their photo, to a member in good
 * standing or grace. Anything else is not found, the same in every case, and is counted as a refusal
 * against the caller as an id that names nobody is (SEC-28). The photo is given by the person's own
 * choice, which the website directory decides, so no session of theirs is asked of the caller, as none is of the
 * entry.
 */
final readonly class ReadWebsiteDirectoryPhoto
{
    /**
     * @param  WebsiteDirectoryListings  $websiteDirectory  What the website directory shows.
     * @param  PersonPhotos  $photos  Gives the photo.
     */
    public function __construct(
        private WebsiteDirectoryListings $websiteDirectory,
        private PersonPhotos $photos,
    ) {}

    /**
     * The photo.
     *
     * @param  Request  $request  The request, marked where the photo is withheld.
     * @param  Person  $personId  The person the path names.
     * @return StoredFileDownload|Refusal A refusal with code `notFound` where the website directory shows no photo
     *                                    of the person; `unavailable` when it cannot be given now.
     */
    public function __invoke(Request $request, Person $personId): StoredFileDownload|Refusal
    {
        $entry = $this->websiteDirectory->shownOf([$personId])[$personId->id] ?? null;
        if ($entry === null || ! $entry->photo) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return $this->photos->shownDownload($personId);
    }
}
