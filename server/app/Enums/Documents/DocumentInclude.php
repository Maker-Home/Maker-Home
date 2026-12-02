<?php

declare(strict_types=1);

namespace App\Enums\Documents;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a document (docs/design.md API-25, R577, CNT-4): what a caller may ask for by name in
 * `include`, answered beside the document under `included`.
 */
enum DocumentInclude: string implements RecordIncludeName
{
    /** Its versions, the first first, fifty to a page, as listDocumentVersions lists them. Given to a caller who reads them: anyone for a document that must be signed. */
    case Versions = 'versions';

    /**
     * The read of a document.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readDocument';
    }
}
