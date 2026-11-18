<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\DocumentContent;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Support\Api\StandardRefusals;
use App\Support\Documents\DocumentForAudience;
use App\Support\Refusal;

/**
 * Read a document for everyone (docs/design.md CNT-1): its title, its body and its files, as it stands. Anyone
 * may read it. A document for a set of people is not read here, and is answered not found, as a retired document
 * is: a person in the set reads it with readDocument.
 */
final readonly class ReadPublicDocument
{
    /**
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(private DocumentAnswers $answers) {}

    /**
     * The document.
     *
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentContent|Refusal A refusal with code `notFound` for a document that is not for everyone.
     */
    public function __invoke(Document|DocumentForAudience $documentId): DocumentContent|Refusal
    {
        return $documentId instanceof Document && $documentId->retired_at === null ? $this->answers->content($documentId) : StandardRefusals::notFound();
    }
}
