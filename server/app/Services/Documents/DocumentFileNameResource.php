<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Documents\AddDocumentFile;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentFile;
use App\Support\Api\Caller;
use App\Support\Api\ResolvedPath;
use App\Support\Documents\DocumentFileName;
use App\Support\Documents\DocumentForAudience;

/**
 * The document that holds the file a write puts at a name, for the check of that write's `If-Match`
 * (docs/design.md API-26, CNT-1): a file put at a name the document already has replaces what a person was
 * shown, so it takes the tag of the document that holds it, built again under the document's lock as
 * {@see DocumentRecordResource} builds it. A file put at a new name replaces nothing, adds a file to the
 * document's set of files, and is asked no tag, as a caller who may not read the document is not.
 */
final readonly class DocumentFileNameResource implements PathRecordResource
{
    /** The path parameter that names the name a file is put at ({@see AddDocumentFile}). */
    public const string PARAMETER = 'documentFileName';

    /**
     * @param  DocumentRecordResource  $documents  The document, locked and answered as its read would.
     */
    public function __construct(private DocumentRecordResource $documents) {}

    /**
     * Lock the document the path names, and answer it as its read would where it holds a file at the name.
     *
     * @param  ResolvedPath  $path  The path's records, the document and the name among them.
     * @param  Caller  $caller  Who is calling.
     * @return ?DocumentResource Null where the name is new on the document, or the caller may not read it.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?DocumentResource
    {
        $name = $path->records[self::PARAMETER] ?? null;
        $named = $path->records[DocumentRecordResource::PARAMETER] ?? null;
        if (! $name instanceof DocumentFileName || (! $named instanceof Document && ! $named instanceof DocumentForAudience)) {
            return null;
        }
        $answer = $this->documents->lockAndGet($path, $caller);
        if ($answer === null) {
            return null;
        }
        $replaces = DocumentFile::query()->where('document_id', DocumentForAudience::documentOf($named)->id)->where('name', $name->value)->exists();

        return $replaces ? $answer : null;
    }
}
