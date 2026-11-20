<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Documents\DocumentBodyFormat;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Support\PublicId;

/**
 * The agreement a signature request asks (docs/design.md AGR-6, CNT-7): the document that must be signed, the
 * version to read and sign, its title, and its text, with how the text is drawn, so the page that signs it
 * draws the version as it is signed.
 */
final readonly class SignatureRequestAgreement
{
    /**
     * @param  PublicId  $documentId  The document that must be signed, the agreement.
     * @param  int  $versionNumber  The version to sign.
     * @param  string  $title  The version's title.
     * @param  string  $body  The version's text, exactly as published.
     * @param  DocumentBodyFormat  $bodyFormat  How the text is drawn: `marks`, with the marks of a page, or
     *                                          `plain`, exactly as typed.
     */
    public function __construct(
        public PublicId $documentId,
        public int $versionNumber,
        public string $title,
        public string $body,
        public DocumentBodyFormat $bodyFormat,
    ) {}

    /**
     * The answer for a version of an agreement.
     *
     * @param  Document  $agreement  The agreement.
     * @param  DocumentVersion  $version  The version, read with its title, its body and its format.
     */
    public static function of(Document $agreement, DocumentVersion $version): self
    {
        return new self($agreement->publicId(), $version->number, $version->title, $version->body, $version->body_format);
    }
}
