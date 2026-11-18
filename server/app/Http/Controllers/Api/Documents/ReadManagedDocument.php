<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Http\Resources\Documents\DocumentContent;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAnswers;
use App\Support\Documents\DocumentForAudience;

/**
 * Read any document as it stands, for the admins who look after documents (docs/design.md CNT-1, CNT-4): its
 * title, its body, its audience and its files, whoever it is for and whether or not the caller is in its
 * audience, so an admin can open a file they attached and find its id again. A retired document is answered
 * as it stands, with no files.
 */
final readonly class ReadManagedDocument
{
    /**
     * @param  DocumentAnswers  $answers  The answer.
     */
    public function __construct(private DocumentAnswers $answers) {}

    /**
     * The document.
     *
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     */
    public function __invoke(Document|DocumentForAudience $documentId): DocumentContent
    {
        if ($documentId instanceof DocumentForAudience) {
            return $this->answers->content($documentId->document, $documentId->current);
        }

        return $this->answers->content($documentId);
    }
}
