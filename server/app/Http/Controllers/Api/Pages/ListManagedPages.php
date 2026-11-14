<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pages\PageHeadingList;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageBook;
use App\Support\Refusal;

/**
 * List every page, for the admins who look after them (docs/design.md CNT-1, CNT-4): each with its title,
 * its audience and the version it stands at, retired ones included, the first made first.
 */
final readonly class ListManagedPages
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
     * One page of every page.
     *
     * @param  PagedListRequest  $request  The page.
     * @return PageHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): PageHeadingList|Refusal
    {
        $page = $this->book->all($request->page());

        return $page instanceof Refusal ? $page : new PageHeadingList($this->answers->headings($page->items), $page->nextCursor);
    }
}
