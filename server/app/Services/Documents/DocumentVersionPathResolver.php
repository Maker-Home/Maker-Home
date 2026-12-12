<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PathRecordResolver;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Support\Documents\DocumentForAudience;

/**
 * Resolves `documentVersionNumber` in a path (docs/design.md CNT-4): a version of the document the path named
 * before it, by its number. A number of the wrong shape, or one the document has no version of, is not found. The
 * version says whether its document must be signed and whose stewards write it, as a file of the document does,
 * so whoever writes the document writes its versions.
 */
final readonly class DocumentVersionPathResolver implements PathRecordResolver
{
    /** What a number is: a whole number from 1, written plainly. */
    public const string NUMBER_PATTERN = '^[1-9][0-9]{0,8}$';

    /**
     * @param  DocumentRepository  $repository  The documents and their versions.
     */
    public function __construct(private DocumentRepository $repository) {}

    /**
     * The version a number names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The document, under `documentId`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?DocumentVersion
    {
        $named = $resolvedBefore['documentId'] ?? null;
        if ((! $named instanceof Document && ! $named instanceof DocumentForAudience) || preg_match('/'.self::NUMBER_PATTERN.'/', $value) !== 1) {
            return null;
        }

        $document = DocumentForAudience::documentOf($named);

        return $this->repository->findVersion($document, (int) $value)?->namedOn($document->mustBeSigned(), $document);
    }

    /**
     * The record it is a part of: it narrows to the `documentId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'documentId';
    }
}
