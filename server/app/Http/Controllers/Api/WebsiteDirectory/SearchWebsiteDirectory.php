<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\WebsiteDirectory;

use App\Http\Requests\WebsiteDirectory\SearchWebsiteDirectoryRequest;
use App\Http\Resources\WebsiteDirectory\WebsiteDirectoryEntry;
use App\Services\WebsiteDirectory\WebsiteDirectoryListings;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * Search the website directory by name and by the values people show, such as their interests and skills
 * (docs/design.md DIR-1 to DIR-3), in small pages, in name order. Only a member in good standing or grace
 * searches, with a token that carries everything they may do, a personal token among them, and never with
 * a key, and their
 * searches are counted against them as well as against where they come from, so the website directory cannot be
 * harvested (DIR-2). A person the website directory does not show is in no page, and no count is given. A page
 * may be short and still have a next cursor. A row leaves out the courses completed, which the read of
 * the entry gives.
 */
final readonly class SearchWebsiteDirectory
{
    /**
     * @param  WebsiteDirectoryListings  $websiteDirectory  The website directory.
     */
    public function __construct(private WebsiteDirectoryListings $websiteDirectory) {}

    /**
     * One page of the people found.
     *
     * @param  SearchWebsiteDirectoryRequest  $request  The words and the page.
     * @return Page<WebsiteDirectoryEntry>|Refusal A refusal with code `malformed` for a cursor this search did not give.
     */
    public function __invoke(SearchWebsiteDirectoryRequest $request): Page|Refusal
    {
        $page = $this->websiteDirectory->search($request->words(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(WebsiteDirectoryEntry::row(...), $page->items), $page->nextCursor);
    }
}
