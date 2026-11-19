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
final class Queues
{
    /** @var array<string, array{startingRole: string, tells: list<string>}> */
    public const array ROWS = [
        'guardianMissing' => ['startingRole' => 'Membership', 'tells' => ['name', 'profile', 'age']],
        'unreachable' => ['startingRole' => 'Membership', 'tells' => ['name', 'profile']],
        'goneQuiet' => ['startingRole' => 'System admin', 'tells' => []],
        'systemFaults' => ['startingRole' => 'System admin', 'tells' => []],
        'securityEvents' => ['startingRole' => 'System admin', 'tells' => []],
        'paymentsToRecover' => ['startingRole' => 'Membership', 'tells' => ['name', 'money']],
        'leaving' => ['startingRole' => 'Membership', 'tells' => ['name', 'account']],
        'sourceOutOfStep' => ['startingRole' => 'Membership', 'tells' => ['name', 'account']],
        'expiredItems' => ['startingRole' => 'Membership', 'tells' => ['name', 'account']],
        'disputes' => ['startingRole' => 'Treasurer', 'tells' => ['name', 'money']],
        'paymentsWithNoMember' => ['startingRole' => 'Treasurer', 'tells' => ['name', 'money']],
        'certificationNotEarned' => ['startingRole' => 'Events', 'tells' => ['name']],
        'attendanceDue' => ['startingRole' => 'Events', 'tells' => []],
        'instructorRequests' => ['startingRole' => 'Events', 'tells' => ['name']],
        'noShows' => ['startingRole' => 'Board member', 'tells' => ['name', 'account']],
        'classDemand' => ['startingRole' => 'Events', 'tells' => []],
        'needsTeacher' => ['startingRole' => 'Events', 'tells' => []],
        'teachingOffers' => ['startingRole' => 'Events', 'tells' => ['name']],
        'instructorApplications' => ['startingRole' => 'Events', 'tells' => ['name']],
        'instructorPay' => ['startingRole' => 'Treasurer', 'tells' => ['name', 'money']],
        'listingsToPost' => ['startingRole' => 'Events', 'tells' => []],
    ];
}
