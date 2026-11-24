<?php

declare(strict_types=1);

namespace Tests\Feature\Permissions;

use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Permissions\Holders\HoldersTable;

/**
 * Nobody gains or loses by holding permissions one by one (docs/design.md PRM-1, PRM-3): every asker of a
 * permission, asked by every type of caller on the sample set, answers as the table of holders written from the
 * code before the change says, cell by cell. The rows meant to differ are the sixteen operations whose refusal
 * to a narrowed personal token without the admin work is now that its scope excludes them, and no other.
 *
 * It asks every operation of the API about seventy times, so it is in the group slow, which the default run
 * leaves out and a landing runs: `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class HoldersTableTest extends HoldersTable
{
    /**
     * The operations whose refusal to a narrowed personal token without the admin work becomes `scopeExcludes`.
     *
     * @var list<string>
     */
    private const array SCOPE_EXCLUDES = [
        'listAllPersonalTokens', 'listGivenRoles', 'listPermissions', 'listPermissionHolders', 'listRoles', 'readRole', 'listLegacySubscriptions',
        'readLegacySubscriptionComparison', 'listRosterTypes', 'listClassRequests', 'listTeachingOffers', 'listInstructorApplications', 'listInstructorEarnings',
        'listInstructorPayments', 'listInstructorPaymentsDue', 'listCertificationHoldings',
    ];

    public function test_every_caller_is_answered_by_every_asker_as_the_table_of_holders_says(): void
    {
        $this->compareTable(self::SCOPE_EXCLUDES);
    }
}
