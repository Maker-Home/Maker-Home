<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Documents\ManagedDocumentHeadingList;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Refusal;

/**
 * List every document, for the admins who look after them (docs/design.md CNT-1, CNT-4): each with its title,
 * its audience, whether that audience can still be chosen, and the version it stands at, retired ones
 * included, the first made first. A document whose audience names a role since retired is shown to nobody,
 * and says so here, so an admin can give it another audience.
 */
final readonly class ListManagedDocuments
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAnswers  $answers  The answer for each.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
    ) {}

    /**
     * One page of every document.
     *
     * @param  PagedListRequest  $request  The document.
     * @return ManagedDocumentHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): ManagedDocumentHeadingList|Refusal
    {
        $list = $this->book->all($request->page());

        return $list instanceof Refusal ? $list : new ManagedDocumentHeadingList($this->answers->managedHeadings($list->items), $list->nextCursor);
    }
}
