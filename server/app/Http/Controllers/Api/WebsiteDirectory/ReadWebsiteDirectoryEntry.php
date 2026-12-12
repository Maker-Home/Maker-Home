<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WebsiteDirectory;

use App\Http\Resources\WebsiteDirectory\WebsiteDirectoryEntry;
use App\Models\People\Person;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Api\ResponseWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one person's entry in the website directory (docs/design.md DIR-1, DIR-2, DIR-4): their name and
 * what they chose to show. Only a member in good standing or grace reads it. A person the website directory does
 * not show, unlisted, lapsed or never on file, is not found, the same in every case, and is counted as a
 * refusal against the caller as an id that names nobody is (SEC-28).
 */
final readonly class ReadWebsiteDirectoryEntry
{
    /**
     * @param  WebsiteDirectoryListings  $websiteDirectory  The website directory.
     */
    public function __construct(private WebsiteDirectoryListings $websiteDirectory) {}

    /**
     * The entry.
     *
     * @param  Request  $request  The request, marked where the entry is withheld.
     * @param  Person  $personId  The person the path names.
     * @return WebsiteDirectoryEntry|Refusal A refusal with code `notFound` for a person the website directory does not show.
     */
    public function __invoke(Request $request, Person $personId): WebsiteDirectoryEntry|Refusal
    {
        $entry = $this->websiteDirectory->shownOf([$personId])[$personId->id] ?? null;
        if ($entry === null) {
            ResponseWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return WebsiteDirectoryEntry::of($entry);
    }
}
