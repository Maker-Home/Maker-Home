<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Documents\DocumentHeadingList;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Refusal;

/**
 * List the documents for everyone (docs/design.md CNT-1): each document shown to everyone, the first made first,
 * by its title. Anyone may read them, signed in or not; a document for a set of people and a retired document are
 * not listed.
 */
final readonly class ListPublicDocuments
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
     * One page of the documents for everyone.
     *
     * @param  PagedListRequest  $request  The document.
     * @return DocumentHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): DocumentHeadingList|Refusal
    {
        $list = $this->book->forEveryone($request->page());

        return $list instanceof Refusal ? $list : new DocumentHeadingList($this->answers->headings($list->items), $list->nextCursor);
    }
}
