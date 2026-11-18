<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Documents\DocumentHeadingList;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * List the documents for a set of people that the caller may see (docs/design.md CNT-1, CNT-2): the documents a
 * portal's navigation leads to, the first made first. A document is listed when the permission function says
 * the caller reaches it, which they do while they are in the set it is shown to; any other is left out, as
 * though it did not exist. The documents for everyone are listed by listPublicDocuments.
 */
final readonly class ListDocuments
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAnswers  $answers  The answer for each.
     * @param  PermissionAnswer  $permissions  Says which documents the caller reaches.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the caller's documents.
     *
     * @param  PagedListRequest  $request  The document.
     * @return DocumentHeadingList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): DocumentHeadingList|Refusal
    {
        $caller = Caller::of($request);
        // Whether the caller reaches a document for a set hangs on the set alone, so it is asked once for each.
        $reached = [];
        $list = $this->book->forAudiences($request->page(), function (DocumentForAudience $document) use ($caller, &$reached): bool {
            $audience = $document->audience->key->value.'/'.$document->audience->recordId;

            return $reached[$audience] ??= $this->permissions->forRecord($caller, Permission::MessagesDocumentRead, $document) === true;
        });
        if ($list instanceof Refusal) {
            return $list;
        }

        return new DocumentHeadingList($this->answers->headings(array_map(static fn (DocumentForAudience $named): Document => $named->document, $list->items)), $list->nextCursor);
    }
}
