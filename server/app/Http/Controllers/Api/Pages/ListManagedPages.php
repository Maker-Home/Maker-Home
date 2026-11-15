<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pages\ManagedPageHeadingList;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageBook;
use App\Support\Refusal;

/**
 * List every page, for the admins who look after them (docs/design.md CNT-1, CNT-4): each with its title,
 * its audience, whether that audience can still be chosen, and the version it stands at, retired ones
 * included, the first made first. A page whose audience names a role since retired is shown to nobody,
 * and says so here, so an admin can give it another audience.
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
     * @return ManagedPageHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ManagedPageHeadingList|Refusal
    {
        $page = $this->book->all($request->page());

        return $page instanceof Refusal ? $page : new ManagedPageHeadingList($this->answers->managedHeadings($page->items), $page->nextCursor);
    }
}
