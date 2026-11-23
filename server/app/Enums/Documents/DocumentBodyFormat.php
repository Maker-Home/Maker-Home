<?php

declare(strict_types=1);

namespace App\Enums\Documents;

/**
 * How the body of a version of a document is drawn (docs/design.md CNT-1, CNT-7, AGR-1). Each version keeps
 * its own, so a version is always drawn as it was drawn when it was published, and signed. A version given as a
 * PDF has no body to draw: what is read is its file. A version that is a link has none either: it is a title and
 * a web address.
 */
enum DocumentBodyFormat: string
{
    /** Drawn with the marks of a page: headings, lists, emphasis and links. Every version published now is. */
    case Marks = 'marks';

    /** Drawn exactly as typed, with no mark drawn: an agreement's versions from before agreements were documents. */
    case Plain = 'plain';

    /**
     * Given as a PDF: the version's body is empty, and its whole is its one PDF file, kept with it by the files
     * part and read as it was published (AGR-1). Only an agreement's versions are.
     */
    case Pdf = 'pdf';

    /**
     * A link: the version's body is empty, and its whole is its title and the web address it sends a person to,
     * which nothing fetches. A document that is a link is one in every version, never signed and holding no file.
     */
    case Link = 'link';
}
