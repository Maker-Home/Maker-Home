<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WebsiteDirectory;

use App\Http\Requests\WebsiteDirectory\ChangeWebsiteDirectoryListingRequest;
use App\Http\Resources\WebsiteDirectory\WebsiteDirectoryListing;
use App\Models\People\Person;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Refusal;

/**
 * Make a person's own choices for the website directory, in place of those they had (docs/design.md DIR-1):
 * whether they are listed, and what of their photo, their certifications and their own fields' values
 * shows. Only the person chooses. The website directory shows them only while they are in good
 * standing or grace (DIR-4).
 */
final readonly class ChangeWebsiteDirectoryListing
{
    /**
     * @param  WebsiteDirectoryListings  $websiteDirectory  The website directory.
     */
    public function __construct(private WebsiteDirectoryListings $websiteDirectory) {}

    /**
     * Make them.
     *
     * @param  ChangeWebsiteDirectoryListingRequest  $request  The choices.
     * @param  Person  $personId  The person the path names.
     * @return WebsiteDirectoryListing|Refusal A refusal with code `invalidArgument` naming each shown field that is not
     *                                         offered in the website directory or that the person has no value of.
     */
    public function __invoke(ChangeWebsiteDirectoryListingRequest $request, Person $personId): WebsiteDirectoryListing|Refusal
    {
        $choices = $this->websiteDirectory->choose($personId, $request->choices());
        if ($choices instanceof Refusal) {
            return $choices;
        }

        return WebsiteDirectoryListing::of($personId, $choices, $this->websiteDirectory->shownOf([$personId])[$personId->id] ?? null, $this->websiteDirectory->ageReasonOf($personId));
    }
}
