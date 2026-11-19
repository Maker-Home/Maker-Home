<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Requests\Documents\SetDocumentSigningRequest;
use App\Http\Resources\Documents\Document as DocumentAnswer;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Services\Documents\DocumentBook;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Make a document one that must be signed, or set the terms of one that must be already (docs/design.md CNT-7,
 * AGR-1, MEM-6): a document that must be signed is an agreement, and only a document for everyone that holds no
 * file can be one. It belongs to the document, so no version is written. Terms that are the stored ones again
 * change nothing. Signing is turned on over the version the caller read, and is refused where the document has
 * moved past it.
 */
final readonly class SetDocumentSigning
{
    /**
     * @param  DocumentBook  $book  The documents.
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(
        private DocumentBook $book,
        private DocumentAnswers $answers,
    ) {}

    /**
     * Set it.
     *
     * @param  SetDocumentSigningRequest  $request  The terms.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentAnswer|Refusal A refusal with code `documentRetired` for a retired document,
     *                                `documentNotSignable` for a document for fewer than everyone or one that
     *                                holds files, `malformed` naming `fromVersion` for signing turned
     *                                on with no version named, `documentChangedSince` for a version the
     *                                document has moved past, or `unavailable` while the server's update has
     *                                not finished.
     */
    public function __invoke(SetDocumentSigningRequest $request, Document|DocumentForAudience $documentId): DocumentAnswer|Refusal
    {
        $document = $this->book->setSigning(DocumentForAudience::documentOf($documentId), $request->holdsMemberships(), $request->signatureLifetimeDays(), $request->fromVersion(), Caller::of($request));

        return $document instanceof Refusal ? $document : $this->answers->one(Caller::of($request), $document);
    }
}
