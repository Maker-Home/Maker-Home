<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Contracts\PeopleSets\PeopleSetWhileRenewable;

/**
 * A record for a set of people whose set is read while what it follows can still be renewed (docs/design.md
 * CNT-7, CERT-6, CERT-7): a document, which the holders of a certification read while their holding is
 * current, due for renewal or expired, so that a member whose certification has just run out still reads the
 * tool's procedure while they renew it. The permission function asks the set's longer reading
 * ({@see PeopleSetWhileRenewable}) for such a record, and the plain one for any other.
 */
interface AudienceWhileRenewableRecord extends AudienceRecord {}
