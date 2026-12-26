<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Documents\DocumentBodyFormat;
use App\Http\Resources\Documents\DocumentVersionFile;
use App\Http\Resources\Documents\DocumentVersionPdf;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Documents\DocumentVersionFile as DocumentVersionFileRecord;
use App\Models\Files\StoredFile;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * The agreement a signature request asks (AGR-6, CNT-7): the document that must be signed, the version to
 * read and sign, its title, and its text, with how the text is drawn, or the PDF it is given as, and the
 * files the version held, so a client draws the version as it is signed, with its own files (CNT-4).
 */
#[Example(['documentId' => 'Jx4pS9mC', 'versionNumber' => 2, 'title' => 'Shop safety agreement', 'body' => 'I will wear eye protection in every shop and ask a steward before using a tool I am not certified on.', 'bodyFormat' => 'markdown'])]
final readonly class SignatureRequestAgreement
{
    /**
     * @param  PublicId  $documentId  The document that must be signed, the agreement.
     * @param  int  $versionNumber  The version to sign.
     * @param  string  $title  The version's title.
     * @param  string  $body  The version's text, exactly as published.
     * @param  DocumentBodyFormat  $bodyFormat  How the text is drawn: `markdown`, as Markdown, `marks`, with the
     *                                          marks of a page, `plain`, exactly as typed, or `pdf`, a version
     *                                          given as a PDF, whose text is empty.
     * @param  ?DocumentVersionPdf  $pdf  The PDF of a version given as one, its size and digest; null for text.
     *                                    The file is fetched by readDocumentVersionPdf.
     * @param  list<DocumentVersionFile>  $files  The files the version held, in the order they were first put,
     *                                            each fetched by readDocumentVersionFile.
     */
    public function __construct(
        public PublicId $documentId,
        public int $versionNumber,
        public string $title,
        public string $body,
        public DocumentBodyFormat $bodyFormat,
        public ?DocumentVersionPdf $pdf,
        public array $files,
    ) {}

    /**
     * The answer for a version of an agreement.
     *
     * @param  Document  $agreement  The agreement.
     * @param  DocumentVersion  $version  The version, read with its title, its body and its format.
     * @param  ?StoredFile  $pdf  Its PDF, where it is given as one; null for text, which is never given one.
     * @param  list<DocumentVersionFileRecord>  $files  The files it held.
     *
     * @throws \LogicException When a version given as a PDF comes without its file, which no version is written without.
     */
    public static function of(Document $agreement, DocumentVersion $version, ?StoredFile $pdf, array $files): self
    {
        if ($version->body_format === DocumentBodyFormat::Pdf && $pdf === null) {
            throw new \LogicException('A version given as a PDF holds its file.');
        }

        return new self($agreement->publicId(), $version->number, $version->title, $version->body, $version->body_format, $pdf === null ? null : DocumentVersionPdf::of($pdf), array_map(static fn (DocumentVersionFileRecord $file): DocumentVersionFile => DocumentVersionFile::of($file), $files));
    }
}
