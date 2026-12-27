<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

use App\Contracts\Includes\RecordIncludeName;

/**
 * The includes of the read of a membership (API-25, MEM-2): what a caller may ask for by name in
 * `include`, answered beside it under `included`.
 *
 * Each is the first page of a list that has an operation of its own, which goes on from the page's `nextCursor`.
 */
enum MembershipInclude: string implements RecordIncludeName
{
    /** The invitations to take a place on its plan that are pending, declined or run out, the latest sent to each address, oldest first, ten to a page, as listMembershipInvitations lists them. A pending one holds a place. Given to a caller who may add people to the plan. */
    case Invitations = 'invitations';

    /**
     * The read of a membership.
     */
    #[\Override]
    public static function read(): string
    {
        return 'readMembership';
    }
}
