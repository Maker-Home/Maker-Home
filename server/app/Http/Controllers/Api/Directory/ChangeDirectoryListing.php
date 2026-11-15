<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Requests\Directory\ChangeDirectoryListingRequest;
use App\Http\Resources\Directory\DirectoryListing;
use App\Models\People\Person;
use App\Services\Directory\DirectoryListings;
use App\Support\Refusal;

/**
 * Make a person's own choices for the member directory, in place of those they had (docs/design.md DIR-1):
 * whether they are listed, and what of their photo, their email address, their certifications and their
 * own fields' values shows. Only the person chooses. The directory shows them only while they are in good
 * standing or grace (DIR-4).
 */
final readonly class ChangeDirectoryListing
{
    /**
     * @param  DirectoryListings  $directory  The directory.
     */
    public function __construct(private DirectoryListings $directory) {}

    /**
     * Make them.
     *
     * @param  ChangeDirectoryListingRequest  $request  The choices.
     * @param  Person  $personId  The person the path names.
     * @return DirectoryListing|Refusal A refusal with code `malformed` naming each shown field that is not
     *                                  offered in the directory or that the person has no value of.
     */
    public function __invoke(ChangeDirectoryListingRequest $request, Person $personId): DirectoryListing|Refusal
    {
        $choices = $this->directory->choose($personId, $request->choices());
        if ($choices instanceof Refusal) {
            return $choices;
        }

        return DirectoryListing::of($personId, $choices, $this->directory->shownOf([$personId])[$personId->id] ?? null, $this->directory->ageReasonOf($personId));
    }
}
