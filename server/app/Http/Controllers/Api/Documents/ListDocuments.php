<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\ListDocumentsRequest;
use App\Http\Resources\Documents\Document;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the documents (CNT-1, CNT-2, API-25, POR-15): the documents the caller may read, by title, then the
 * first made first, or kept to the documents a program or a certification carries, in the order it shows them
 * (CNT-7).
 *
 * Anyone may call it, and it lists for each caller the documents they may read, as readDocument answers them:
 * every document for everyone, and each document for a set of people the caller is in. A caller who holds the
 * permission to read every document or to manage documents is given every one, retired ones included. Whether
 * the caller is in a set is asked once for each set among them. A personal token lists what its person
 * would; a link's token lists the documents for everyone alone. The list is paged by title, so a document retitled between two pages may be
 * listed twice or missed.
 */
final readonly class ListDocuments
{
    /** The documents, and the answer for each. */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentResources $resources,
    ) {}

    /**
     * One page of the caller's documents.
     *
     * @param  ListDocumentsRequest  $request  The filter and the page.
     * @return Page<Document>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListDocumentsRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $list = $this->repository->readable($caller, $request->page(), $request->inMenu(), $request->signing(), $request->programId(), $request->certificationId(), $request->retired());
        if ($list instanceof Refusal) {
            return $list;
        }

        return $list->withItems($this->resources->rows($caller, $list->items));
    }
}
