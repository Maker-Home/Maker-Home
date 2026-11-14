<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Resources\Directory\DirectoryEntry;
use App\Models\People\Person;
use App\Services\Directory\DirectoryListings;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one person's entry in the member directory (docs/design.md DIR-1, DIR-2, DIR-4): their name and
 * what they chose to show. Only a member in good standing or grace reads it. A person the directory does
 * not show, unlisted, lapsed or never on file, is not found, the same in every case, and is counted as a
 * refusal against the caller as an id that names nobody is (SEC-28).
 */
final readonly class ReadDirectoryEntry
{
    /**
     * @param  DirectoryListings  $directory  The directory.
     */
    public function __construct(private DirectoryListings $directory) {}

    /**
     * The entry.
     *
     * @param  Request  $request  The request, marked where the entry is withheld.
     * @param  Person  $personId  The person the path names.
     * @return DirectoryEntry|Refusal A refusal with code `notFound` for a person the directory does not show.
     */
    public function __invoke(Request $request, Person $personId): DirectoryEntry|Refusal
    {
        $entry = $this->directory->shownOf([$personId])[$personId->id] ?? null;
        if ($entry === null) {
            AnswerWithheld::mark($request);

            return StandardRefusals::notFound();
        }

        return DirectoryEntry::of($entry);
    }
}
