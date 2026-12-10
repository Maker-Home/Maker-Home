<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\Document;
use App\ApiClient\DocumentBodyFormat;
use App\ApiClient\DocumentSummary;
use App\ApiClient\DocumentVersionPdf;
use App\Http\Controllers\Public\Documents\ShowVersionPdf;

/**
 * The PDF of a version given as one (docs/design.md AGR-1, AGR-2, SEC-17), as <x-feature::documents.version-body> draws it in
 * the place of the text: the version's title, its size, and the address on the frontend that opens the
 * whole file in the device's own viewer ({@see ShowVersionPdf}). The
 * PDF itself is never drawn inside a page. `agreement` says whether the document is an agreement, which
 * the link's words name.
 */
final readonly class VersionPdf
{
    /** The frontend's address of a version's PDF, the route `documents.versions.pdf` (routes/web/documentPdfs.php). */
    public const string ADDRESS = '/documents/{documentId}/versions/{versionNumber}/pdf';

    /**
     * @param  string  $address  The frontend's address that serves the file.
     * @param  string  $title  The version's title.
     * @param  int  $sizeBytes  The file's size, in bytes, as the API gave it.
     * @param  bool  $agreement  Whether the document is an agreement.
     */
    private function __construct(
        public string $address,
        public string $title,
        public int $sizeBytes,
        public bool $agreement,
    ) {}

    /**
     * The PDF of one version.
     *
     * @param  string  $documentId  The document's id.
     * @param  int  $number  The version's number.
     * @param  string  $title  The version's title.
     * @param  DocumentVersionPdf  $pdf  The file, as the API gave it.
     * @param  bool  $agreement  Whether the document is an agreement.
     */
    public static function of(string $documentId, int $number, string $title, DocumentVersionPdf $pdf, bool $agreement): self
    {
        return new self(self::address($documentId, $number), $title, $pdf->sizeBytes, $agreement);
    }

    /**
     * The frontend's address of the PDF of the version a document stands at, where that version is given as one,
     * so a list links it straight to its file (<x-document-link>); null for any other document.
     *
     * @param  Document|DocumentSummary  $document  The document, as a list or another record gives it.
     */
    public static function ofCurrent(Document|DocumentSummary $document): ?string
    {
        return $document->bodyFormat === DocumentBodyFormat::Pdf ? self::address($document->id, $document->version) : null;
    }

    /**
     * The frontend's address of one version's PDF.
     *
     * @param  string  $documentId  The document's id.
     * @param  int  $number  The version's number.
     */
    private static function address(string $documentId, int $number): string
    {
        return strtr(self::ADDRESS, ['{documentId}' => rawurlencode($documentId), '{versionNumber}' => (string) $number]);
    }
}
