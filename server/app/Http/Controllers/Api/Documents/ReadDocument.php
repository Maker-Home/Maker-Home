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
 * Read a document for a set of people (docs/design.md CNT-1, CNT-2): its title, its body and its files, as it
 * stands. A caller outside the set is refused with `audienceExcludes`, which names the set the document is
 * for, since a document is no person's record and its being there is no secret (decision 52 of the plan). A
 * document for everyone is read with readPublicDocument, and a retired document by nobody.
 */
final readonly class ReadDocument
{
    /**
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(private DocumentAnswers $answers) {}

    /**
     * The document.
     *
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @return DocumentContent|Refusal A refusal with code `notFound` for a retired document.
     */
    public function __invoke(Document|DocumentForAudience $documentId): DocumentContent|Refusal
    {
        if ($documentId instanceof DocumentForAudience) {
            return $this->answers->content($documentId->document, $documentId->current);
        }

        return $documentId->retired_at === null ? $this->answers->content($documentId) : StandardRefusals::notFound();
    }
}
