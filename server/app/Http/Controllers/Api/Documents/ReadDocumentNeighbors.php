<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Documents\ReadDocumentNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentRepository;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Read where a document stands in the list of documents (docs/design.md ADM-1, CNT-1, CNT-7): the documents
 * before and after it under the list's own filters and order, as listing the documents gives them to the caller,
 * its place and the total, so that a document's page can step through the list it was opened from. Each neighbor
 * is named by the title of the version it stands at. The list is worked out afresh and nothing is kept.
 *
 * Anyone may call it, as anyone may list the documents. The document the path names is refused as reading it is,
 * before anything of the list is read, and counted the same. The list is the one the caller is given
 * ({@see DocumentRepository::readableQuery()}): a document it would not give them is never a neighbor and never counted.
 * A steward who writes a document the list does not give them reads its place: it is not in their list, and its
 * neighbors are the documents of their list on either side of its title. In a list kept to what a program or a
 * certification carries, a document it does not carry, or an id that names none, has nothing beside it.
 */
final readonly class ReadDocumentNeighbors
{
    /**
     * @param  DocumentRepository  $repository  Whether the caller may read it, and the list.
     */
    public function __construct(
        private DocumentRepository $repository,
    ) {}

    /**
     * The document's place.
     *
     * @param  ReadDocumentNeighborsRequest  $request  The list's filters.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` naming `messages.document.view` for a
     *                               retired document to a caller who does not read every document,
     *                               `scopeExcludes` for a document for a set to a token that carries no roles,
     *                               or `audienceExcludes` naming the set to a caller outside it.
     */
    public function __invoke(ReadDocumentNeighborsRequest $request, Document|DocumentForAudience $documentId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $document = DocumentForAudience::documentOf($documentId);
        $current = $documentId instanceof DocumentForAudience ? $documentId->current : null;

        $refused = $this->repository->refusalToRead($caller, $document, $current);
        if ($refused !== null) {
            return $refused->code === RefusalCode::PermissionMissing ? RecordPermissions::notPermitted($request, Permission::MessagesDocumentView) : $refused;
        }
        $neighbors = $this->repository->neighbors($caller, $document, $request->inMenu(), $request->signing(), $request->programId(), $request->certificationId(), $request->retired());

        return ListNeighbors::of($neighbors->map(static fn (Document $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), (string) $neighbor->getAttribute('current_title'))));
    }
}
