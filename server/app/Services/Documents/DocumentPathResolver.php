<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PathRecordResolver;
use App\Models\Documents\Document;
use App\Support\Documents\DocumentForAudience;

/**
 * Resolves `documentId` in a path (docs/design.md SEC-10, CNT-2): a document by its public id, retired or not. A
 * document shown to a set of people is given as {@see DocumentForAudience}, which the permission function reaches
 * through `audience`; a document for everyone, and a retired one, as its plain record, which only a caller who
 * holds the permission for every document reaches. So a reader is refused a document for a set they are not in
 * with that set named, and is answered not found for a document for everyone at this address, where the public
 * one serves it, and for a retired document. Whether the caller may reach it is the permission function's,
 * asked next.
 */
final readonly class DocumentPathResolver implements PathRecordResolver
{
    /**
     * @param  DocumentBook  $book  The documents.
     */
    public function __construct(private DocumentBook $book) {}

    /**
     * The document an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Document|DocumentForAudience|null
    {
        $document = $this->book->find($value);

        return $document === null ? null : $this->book->inPath($document);
    }
}
