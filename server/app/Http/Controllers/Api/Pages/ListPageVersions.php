<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pages\PageVersionList;
use App\Models\Pages\Page;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageBook;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * List a page's versions (docs/design.md CNT-4): every change to it, each the whole page as that change
 * left it, with who made it, the first first. A retired page's versions are kept and listed.
 */
final readonly class ListPageVersions
{
    /**
     * @param  PageBook  $book  The pages and their versions.
     * @param  PageAnswers  $answers  The answer for each.
     */
    public function __construct(
        private PageBook $book,
        private PageAnswers $answers,
    ) {}

    /**
     * One page of the versions.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Page|PageForAudience  $pageId  The page the path names.
     * @return PageVersionList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Page|PageForAudience $pageId): PageVersionList|Refusal
    {
        $page = PageForAudience::pageOf($pageId);
        $versions = $this->book->versions($page, $request->page());

        return $versions instanceof Refusal ? $versions : new PageVersionList($this->answers->versions($page, $versions->items), $versions->nextCursor);
    }
}
