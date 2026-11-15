<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Resources\Directory\DirectoryListing;
use App\Models\People\Person;
use App\Services\Directory\DirectoryListings;

/**
 * Read a person's own choices for the member directory, and whether it shows them now (docs/design.md
 * DIR-1, DIR-4): only the person reads them. A person who never chose is not listed, and shows nothing.
 */
final readonly class ReadDirectoryListing
{
    /**
     * @param  DirectoryListings  $directory  The directory.
     */
    public function __construct(private DirectoryListings $directory) {}

    /**
     * The choices.
     *
     * @param  Person  $personId  The person the path names.
     */
    public function __invoke(Person $personId): DirectoryListing
    {
        return DirectoryListing::of($personId, $this->directory->choicesOf($personId), $this->directory->shownOf([$personId])[$personId->id] ?? null, $this->directory->ageReasonOf($personId));
    }
}
