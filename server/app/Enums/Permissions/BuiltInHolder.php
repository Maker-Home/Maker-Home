<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

use App\Enums\Catalogue\Relationship;

/**
 * Who a permission is built in for that is no relationship to a record (docs/design.md PRM-15, DIR-2, REF-1): a
 * route names one in the same place as a {@see Relationship}, and the contract's `x-builtIn` carries its value
 * among the relationships.
 */
enum BuiltInHolder: string
{
    /** Any signed-in person, for what is their own where the path names no record. */
    case SignedIn = 'signedIn';

    /**
     * A member in good standing, or in grace. Named alone on an operation built in alone, it holds the permission
     * for every record, as the website directory's search; named with others, or beside the every-record key,
     * for the caller's own record, as a member's own referrals.
     */
    case GoodStanding = 'goodStanding';

    /**
     * The words a screen shows for the holder of a built-in permission.
     */
    public function title(): string
    {
        return match ($this) {
            self::SignedIn => 'Any signed-in person',
            self::GoodStanding => 'A member in good standing',
        };
    }
}
