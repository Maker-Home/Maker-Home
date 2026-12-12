<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PathRecordResolver;
use App\Models\Documents\Document;
use App\Support\Documents\DocumentForAudience;

/**
 * Resolves `documentId` in a path (docs/design.md SEC-10, CNT-2): a document by its public id, retired or not. A
 * document for a set of people, the audience being the document's own, is given as {@see DocumentForAudience},
 * which the permission function reaches through `audience`; a document for everyone, and a retired one, as its
 * plain record. Who may read a document is asked by its reads ({@see DocumentRepository::refusalToRead()}); an
 * operation that changes one asks the permission function next.
 */
final readonly class DocumentPathResolver implements PathRecordResolver
{
    /**
     * @param  DocumentRepository  $repository  The documents.
     */
    public function __construct(private DocumentRepository $repository) {}

    /**
     * The document an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): Document|DocumentForAudience|null
    {
        $document = $this->repository->find($value);

        return $document === null ? null : $this->repository->inPath($document);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
