<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\DocumentVersion;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion as DocumentVersionRecord;
use App\Services\Documents\DocumentAnswers;
use App\Support\Documents\DocumentForAudience;

/**
 * Read one version of a document (docs/design.md CNT-4): the whole document as that change left it, and who made
 * it.
 */
final readonly class ReadDocumentVersion
{
    /**
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(private DocumentAnswers $answers) {}

    /**
     * The version.
     *
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentVersionRecord  $documentVersionNumber  The version of it the path names.
     */
    public function __invoke(Document|DocumentForAudience $documentId, DocumentVersionRecord $documentVersionNumber): DocumentVersion
    {
        return $this->answers->versions(DocumentForAudience::documentOf($documentId), [$documentVersionNumber])[0];
    }
}
