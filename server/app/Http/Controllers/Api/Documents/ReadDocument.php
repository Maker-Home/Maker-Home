<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Documents\ReadDocumentRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentRepository;
use App\Services\Documents\DocumentResources;
use App\Services\Includes\IncludeReader;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Read a document (docs/design.md CNT-1, CNT-2, API-25): the portal's page of a document, and the admin's, as it
 * stands, with its body and its files.
 *
 * Anyone may call it, and it answers each caller what they may read. A document for everyone is read by every
 * caller. A document for a set of people is read by the people in the set and by a caller who holds the
 * permission to read every document or to manage documents, who reads every document; a personal token
 * reads what its person would. A link's token is refused with `scopeExcludes`, and anyone else with
 * `audienceExcludes`, which names the set, since a document is no person's record and its being there is no secret. A retired document is read only by a
 * caller who reads every document, and anyone else is refused naming the permission to read every document.
 * An id that names no document is not found. Whether its audience can still be chosen
 * is given only to a caller who reads every document.
 *
 * A caller names in `include` what to give beside it (API-25, R577, R579): its versions, the first page of
 * listDocumentVersions, given to a caller who reads them. The answer then carries `included`, `includable` and
 * `includeWaiting`; without `include` the document alone is answered.
 */
final readonly class ReadDocument
{
    /**
     * @param  DocumentRepository  $repository  Whether the caller may read it.
     * @param  DocumentResources  $resources  The answer.
     * @param  IncludeReader  $includes  Gives the includes named.
     */
    public function __construct(
        private DocumentRepository $repository,
        private DocumentResources $resources,
        private IncludeReader $includes,
    ) {}

    /**
     * The document.
     *
     * @param  ReadDocumentRequest  $request  The includes named, and the caller.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentResource|Refusal A refusal with code `permissionMissing` naming `messages.document.view` for
     *                                  a retired document to a caller who does not read every document, `scopeExcludes`
     *                                  for a document for a set to a token that carries no roles, or
     *                                  `audienceExcludes` naming the set to a caller outside it.
     */
    public function __invoke(ReadDocumentRequest $request, Document|DocumentForAudience $documentId): DocumentResource|Refusal
    {
        $caller = Caller::of($request);
        $document = DocumentForAudience::documentOf($documentId);
        $current = $documentId instanceof DocumentForAudience ? $documentId->current : null;

        $refused = $this->repository->refusalToRead($caller, $document, $current);
        if ($refused !== null) {
            return $refused->code === RefusalCode::PermissionMissing ? RecordPermissions::notPermitted($request, Permission::MessagesDocumentView) : $refused;
        }

        $answer = $this->resources->one($caller, $document, $current);

        return $request->sentInclude() ? $answer->withIncluded($this->includes->read($caller, $document, $document->publicId(), $request->includes())) : $answer;
    }
}
