<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pages\PageHeadingList;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageBook;
use App\Support\Refusal;

/**
 * List the pages for everyone (docs/design.md CNT-1): each page shown to everyone, the first made first,
 * by its title. Anyone may read them, signed in or not; a page for a set of people and a retired page are
 * not listed.
 */
final readonly class ListPublicPages
{
    /**
     * @param  PageBook  $book  The pages.
     * @param  PageAnswers  $answers  The answer for each.
     */
    public function __construct(
        private PageBook $book,
        private PageAnswers $answers,
    ) {}

    /**
     * One page of the pages for everyone.
     *
     * @param  PagedListRequest  $request  The page.
     * @return PageHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): PageHeadingList|Refusal
    {
        $page = $this->book->forEveryone($request->page());

        return $page instanceof Refusal ? $page : new PageHeadingList($this->answers->headings($page->items), $page->nextCursor);
    }
}
