<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\DocumentBodyFormat;
use App\Support\Admin\AgreementWords;

/**
 * The body of one version of a document, ready to be drawn as that version is drawn (docs/design.md AGR-1,
 * CNT-7; the contract's `bodyFormat`), which <x-version-body> draws on every page that shows a version's
 * text, an agreement's above all, so a version always reads as it did when it was published and signed.
 * A version of the format `marks` is read into blocks by the server's marks ({@see DocumentMarks}); a
 * version of the format `plain` is kept as typed, one paragraph a line, the empty lines left out, and
 * nothing in it is read as a mark ({@see AgreementWords::paragraphs()}). A format this frontend does not
 * know is drawn as typed too, so no mark is ever drawn that its writer did not mean. A body whose format
 * the API leaves out is a document's read with no version named, which is drawn with the marks, as every
 * version published now is. A version of the format `pdf`, given its file ({@see VersionPdf}), is a PDF: it
 * has no blocks and no paragraphs, is not empty, and is drawn as a link that opens the whole file in the
 * device's own viewer, never inside the page (AGR-1, AGR-2).
 */
final readonly class VersionBody
{
    /**
     * @param  ?list<DocumentBlock>  $blocks  The body in blocks, for one drawn with the marks; null for one drawn as typed.
     * @param  list<string>  $paragraphs  The body's paragraphs, for one drawn as typed; empty for one drawn with the marks.
     * @param  ?VersionPdf  $pdf  The version's PDF, for one given as a PDF; null for any other.
     */
    private function __construct(
        public ?array $blocks,
        public array $paragraphs,
        public ?VersionPdf $pdf = null,
    ) {}

    /**
     * A version's body, by its format.
     *
     * @param  string  $body  The body, exactly as the API gave it.
     * @param  DocumentBodyFormat|string|null  $format  The version's `bodyFormat`, as the API gave it.
     * @param  list<string>  $fileIds  The ids of the files the body may name, for one drawn with the marks; none for an agreement.
     * @param  ?VersionPdf  $pdf  The version's PDF, where the API gave one; null otherwise.
     */
    public static function of(string $body, DocumentBodyFormat|string|null $format, array $fileIds = [], ?VersionPdf $pdf = null): self
    {
        if ($format === DocumentBodyFormat::Pdf && $pdf !== null) {
            return new self(null, [], $pdf);
        }
        if ($format === null || $format === DocumentBodyFormat::Marks) {
            return new self(DocumentMarks::blocks($body, $fileIds), []);
        }

        return new self(null, AgreementWords::paragraphs($body));
    }

    /**
     * Whether it is drawn as typed, with no mark read.
     */
    public function plain(): bool
    {
        return $this->blocks === null && $this->pdf === null;
    }

    /**
     * Whether there is nothing to draw.
     */
    public function isEmpty(): bool
    {
        if ($this->pdf !== null) {
            return false;
        }

        return $this->blocks === null ? $this->paragraphs === [] : $this->blocks === [];
    }
}
