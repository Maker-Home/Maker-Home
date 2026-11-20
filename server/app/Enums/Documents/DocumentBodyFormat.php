<?php

declare(strict_types=1);

namespace App\Enums\Documents;

/**
 * How the body of a version of a document is drawn (docs/design.md CNT-1, CNT-7, AGR-1). Each version keeps
 * its own, so a version is always drawn as it was drawn when it was published, and signed.
 */
enum DocumentBodyFormat: string
{
    /** Drawn with the marks of a page: headings, lists, emphasis and links. Every version published now is. */
    case Marks = 'marks';

    /** Drawn exactly as typed, with no mark drawn: an agreement's versions from before agreements were documents. */
    case Plain = 'plain';
}
