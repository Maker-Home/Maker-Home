<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Directory;

use App\Http\Requests\Directory\SearchDirectoryRequest;
use App\Http\Resources\Directory\DirectoryEntry;
use App\Services\Directory\DirectoryListings;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * Search the member directory by name and by the values people show, such as their interests and skills
 * (docs/design.md DIR-1 to DIR-3), in small pages, in name order. Only a member in good standing or grace
 * searches, with a token that carries everything they may do, a personal token among them, and never with
 * a key, and their
 * searches are counted against them as well as against where they come from, so the directory cannot be
 * harvested (DIR-2). A person the directory does not show is in no page, and no count is given. A page
 * may be short and still have a next cursor. A row leaves out the courses completed, which the read of
 * the entry gives.
 */
final readonly class SearchDirectory
{
    /**
     * @param  DirectoryListings  $directory  The directory.
     */
    public function __construct(private DirectoryListings $directory) {}

    /**
     * One page of the people found.
     *
     * @param  SearchDirectoryRequest  $request  The words and the page.
     * @return Page<DirectoryEntry>|Refusal A refusal with code `malformed` for a cursor this search did not give.
     */
    public function __invoke(SearchDirectoryRequest $request): Page|Refusal
    {
        $page = $this->directory->search($request->words(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(DirectoryEntry::row(...), $page->items), $page->nextCursor);
    }
}
