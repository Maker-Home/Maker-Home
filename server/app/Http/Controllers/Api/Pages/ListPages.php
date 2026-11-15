<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pages;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Pages\PageHeadingList;
use App\Models\Pages\Page;
use App\Services\Pages\PageAnswers;
use App\Services\Pages\PageBook;
use App\Support\Api\Caller;
use App\Support\Pages\PageForAudience;
use App\Support\Refusal;

/**
 * List the pages for a set of people that the caller may see (docs/design.md CNT-1, CNT-2): the pages a
 * portal's navigation leads to, the first made first. A page is listed when the permission function says
 * the caller reaches it, which they do while they are in the set it is shown to; any other is left out, as
 * though it did not exist. The pages for everyone are listed by listPublicPages.
 */
final readonly class ListPages
{
    /**
     * @param  PageBook  $book  The pages.
     * @param  PageAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Says which pages the caller reaches.
     */
    public function __construct(
        private PageBook $book,
        private PageAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the caller's pages.
     *
     * @param  PagedListRequest  $request  The page.
     * @return PageHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): PageHeadingList|Refusal
    {
        $caller = Caller::of($request);
        // Whether the caller reaches a page for a set hangs on the set alone, so it is asked once for each.
        $reached = [];
        $page = $this->book->forAudiences($request->page(), function (PageForAudience $page) use ($caller, &$reached): bool {
            $audience = $page->audience->key->value.'/'.$page->audience->recordId;

            return $reached[$audience] ??= $this->permissions->forRecord($caller, Permission::MessagesPageRead, $page) === true;
        });
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PageHeadingList($this->answers->headings(array_map(static fn (PageForAudience $named): Page => $named->page, $page->items)), $page->nextCursor);
    }
}
