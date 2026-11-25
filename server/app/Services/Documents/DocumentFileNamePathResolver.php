<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PathRecordResolver;
use App\Models\Documents\Document;
use App\Support\Documents\DocumentFileName;
use App\Support\Documents\DocumentForAudience;

/**
 * Resolves `documentFileName` in a path (docs/design.md CNT-1): the name a file is put at on a document, which
 * need not name a file yet, since putting one there is how a file is added. A name of the wrong shape is
 * not found. It carries whether its document must be signed, and its document, which says whose stewards write
 * it, so that whoever writes the document writes it.
 */
final readonly class DocumentFileNamePathResolver implements PathRecordResolver
{
    /**
     * The name a segment holds.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The document, under `documentId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?DocumentFileName
    {
        $named = $resolvedBefore['documentId'] ?? null;
        $document = $named instanceof Document || $named instanceof DocumentForAudience ? DocumentForAudience::documentOf($named) : null;

        return DocumentFileName::isName($value) ? new DocumentFileName($value, $named instanceof Document && $named->mustBeSigned(), $document) : null;
    }

    /**
     * None: it reads the record before it only to join its own to it, so its id is judged as a first record.
     */
    #[\Override]
    public function partOf(): ?string
    {
        return null;
    }
}
