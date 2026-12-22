<?php

declare(strict_types=1);

namespace App\Enums\Certifications;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a certification (docs/design.md API-25, R577, CERT-6): what a caller may ask for by
 * name in `include`, answered beside the certification under `included`. Each is the first page of a list that has
 * an operation of its own, which goes on from the page's `nextCursor`.
 */
enum CertificationInclude: string implements RecordIncludeName
{
    /** Who holds the certification, revoked holdings included, by the holder's name, fifty to a page, as listCertificationHoldings lists them with the certification as its filter. */
    case Holdings = 'holdings';

    /**
     * The read of a certification.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readCertification';
    }
}
