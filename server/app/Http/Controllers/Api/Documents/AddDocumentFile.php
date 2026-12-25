<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Documents;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Documents\AddDocumentFileRequest;
use App\Http\Resources\Documents\Document as DocumentResource;
use App\Models\Documents\Document;
use App\Services\Documents\DocumentAuthors;
use App\Services\Documents\DocumentFiles;
use App\Services\Documents\DocumentResources;
use App\Support\Api\Caller;
use App\Support\Documents\DocumentFileName;
use App\Support\Documents\DocumentForAudience;
use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * Put a file on a document at a name (CNT-1, CNT-3): a picture, a document or plain text, its bytes the body of
 * the call. Its type is decided from its bytes and it is
 * held to the size a document's file may have. A file put at a name the document has already replaces that file
 * and keeps its id, so the document's body still names it. It is kept for the document, outside the web root, and
 * reached only through the document. Putting a file is a change to the document, so the document stands at its next
 * version, which lists its files and who put this one; the bytes of a file it replaces are not kept. It answers
 * the document as its read gives it, with its files and its new tag.
 */
final readonly class AddDocumentFile
{
    /** The documents' files, who is putting one, and the answer. */
    public function __construct(
        private DocumentFiles $files,
        private DocumentAuthors $authors,
        private DocumentResources $resources,
    ) {}

    /**
     * Put it.
     *
     * @param  AddDocumentFileRequest  $request  The file.
     * @param  Document|DocumentForAudience  $documentId  The document the path names.
     * @param  DocumentFileName  $documentFileName  The name the path puts it at.
     * @return DocumentResource|Refusal A refusal with code `fileRefused` for a file of a type a document does not take,
     *                                  too large or empty; `requestTooLarge` for a body past what one request may
     *                                  carry; `documentRetired` for a retired document; `documentIsLink` for a link,
     *                                  which takes no file; `unavailable` when no storage plugin
     *                                  can take it now, when fewer bytes arrived than the call stated, or for a key
     *                                  while a version cannot keep it.
     */
    public function __invoke(AddDocumentFileRequest $request, Document|DocumentForAudience $documentId, DocumentFileName $documentFileName): DocumentResource|Refusal
    {
        $by = $this->authors->of($request);
        if ($by instanceof Refusal) {
            return $by;
        }
        $sent = $request->sentFile($this->files->largestBytes());
        if ($sent instanceof Refusal) {
            return $sent;
        }
        $document = DocumentForAudience::documentOf($documentId);
        $put = $this->files->put($document, $documentFileName, $sent, $by, Caller::of($request));
        if ($put instanceof FileRefused) {
            return new Refusal(RefusalCode::FileRefused, 'A document does not take that file: it takes pictures, PDF documents and plain text, up to 20 MB.', "The file was refused: {$put->reason->value}.", ['file' => 'This file is not taken.']);
        }

        return $put instanceof Refusal ? $put : $this->resources->one(Caller::of($request), $document->refresh());
    }
}
