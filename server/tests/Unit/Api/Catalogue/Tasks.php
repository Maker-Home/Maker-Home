<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each queue starts with and tells (docs/design.md R59, R106, R108, SEC-10), written by hand: the
 * role it is given to when the system starts, by the role's name as the starting roles give it, and the
 * visibility classes of a person's fields its items tell of the person each is about, which a caller must
 * see for that person to be given the item. A queue whose items are about no person tells none. A queue
 * added to the catalogue adds its row here.
 */
final class Tasks
{
    /** @var array<string, array{startingRole: string, tells: list<string>}> */
    public const array ROWS = [
        'guardianMissing' => ['startingRole' => 'Membership', 'tells' => ['profile', 'private']],
        'membersWithoutAccessYet' => ['startingRole' => 'Membership', 'tells' => ['account']],
        'unreachable' => ['startingRole' => 'Membership', 'tells' => ['profile']],
        'goneQuiet' => ['startingRole' => 'System admin', 'tells' => []],
        'systemFaults' => ['startingRole' => 'System admin', 'tells' => []],
        'securityEvents' => ['startingRole' => 'System admin', 'tells' => []],
        'paymentsToRecover' => ['startingRole' => 'Membership', 'tells' => ['money']],
        'sourceOutOfStep' => ['startingRole' => 'Membership', 'tells' => ['account']],
        'expiredItems' => ['startingRole' => 'Membership', 'tells' => ['account']],
        'disputes' => ['startingRole' => 'Treasurer', 'tells' => ['money']],
        'accountingPostings' => ['startingRole' => 'Treasurer', 'tells' => ['money']],
        'paymentsWithNoMember' => ['startingRole' => 'Treasurer', 'tells' => ['money']],
        'certificationNotEarned' => ['startingRole' => 'Events', 'tells' => []],
        'attendanceDue' => ['startingRole' => 'Events', 'tells' => []],
        'instructorRequests' => ['startingRole' => 'Events', 'tells' => []],
        'noShows' => ['startingRole' => 'Board member', 'tells' => ['account']],
        'demand' => ['startingRole' => 'Events', 'tells' => []],
        'needsTeacher' => ['startingRole' => 'Events', 'tells' => []],
        'teachingOffers' => ['startingRole' => 'Events', 'tells' => []],
        'instructorApplications' => ['startingRole' => 'Events', 'tells' => []],
        'instructorPay' => ['startingRole' => 'Treasurer', 'tells' => ['money']],
        'reimbursements' => ['startingRole' => 'Treasurer', 'tells' => ['money']],
        'listingsToPost' => ['startingRole' => 'Events', 'tells' => []],
        'feedback' => ['startingRole' => 'System admin', 'tells' => []],
        'violationsToReview' => ['startingRole' => 'Board member', 'tells' => ['violations']],
    ];
}
