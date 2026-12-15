<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The types of record a holding of a role can be limited to (docs/design.md PRM-5, R190): what the mark
 * `mayBeLimitedTo` of a permission in `x-catalogues.permissions` names. A limited holding gives its
 * permissions only on that one record and what is under it.
 */
enum HoldingLimitType: string
{
    /** One mailing list: sending is limited to it (MSG-7). */
    case MailingList = 'mailingList';

    /** One area: the area itself and every area inside it, with their tools and the hardware there (D126, D284, D285, ACC-29). */
    case Area = 'area';

    /** One program: an instructor for their own classes, with the certifications the program grants or refreshes (CERT-1, CERT-4, CERT-9). */
    case Program = 'program';
}
