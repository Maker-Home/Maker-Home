<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Support\Permissions\HoldingLimit;

/**
 * A record a limited holding can reach (docs/design.md PRM-5, MSG-7): a blast, which is under the
 * mailing lists it goes to. The part that owns the record says whether it is under a limit; the
 * permission function then gives a limited holding's permissions on it, and on no record that is not.
 */
interface LimitedRecord
{
    /**
     * Whether the record is wholly under the limit: a blast to one list is under that list, and one to
     * two lists is under neither alone.
     *
     * @param  HoldingLimit  $limit  The limit a holding carries.
     */
    public function isUnderLimit(HoldingLimit $limit): bool;
}
