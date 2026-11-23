<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WebsiteDirectory;

use App\Http\Resources\WebsiteDirectory\WebsiteDirectoryListing;
use App\Models\People\Person;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;

/**
 * Read a person's own choices for the website directory, and whether it shows them now (docs/design.md
 * DIR-1, DIR-4): only the person reads them. A person who never chose is not listed, and shows nothing.
 */
final readonly class ReadWebsiteDirectoryListing
{
    /**
     * @param  WebsiteDirectoryListings  $websiteDirectory  The website directory.
     */
    public function __construct(private WebsiteDirectoryListings $websiteDirectory) {}

    /**
     * The choices.
     *
     * @param  Person  $personId  The person the path names.
     */
    public function __invoke(Person $personId): WebsiteDirectoryListing
    {
        return WebsiteDirectoryListing::read($personId, $this->websiteDirectory);
    }
}
