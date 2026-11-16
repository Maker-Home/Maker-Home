<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The types of record a holding of a role can be limited to (docs/design.md PRM-5, R190): what the mark
 * `mayBeLimitedTo` of a permission in `x-catalogues.permissions` names. A limited holding gives its
 * permissions only on that one record and what is under it. The type of a course comes with the part that
 * holds that record.
 */
enum HoldingLimitType: string
{
    /** One mailing list: sending is limited to it (MSG-7). */
    case MailingList = 'mailingList';

    /** One shop: its tools, its areas and the hardware there (D109, D126, ACC-29). */
    case Shop = 'shop';
}
