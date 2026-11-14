<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The kinds of record a holding of a role can be limited to (docs/design.md PRM-5, R190): what the mark
 * `mayBeLimitedTo` of a permission in `x-catalogues.permissions` names. A limited holding gives its
 * permissions only on that one record and what is under it. The kinds of a course and of a shop come with
 * the parts that hold those records.
 */
enum HoldingLimitKind: string
{
    /** One mailing list: sending is limited to it (MSG-7). */
    case MailingList = 'mailingList';
}
