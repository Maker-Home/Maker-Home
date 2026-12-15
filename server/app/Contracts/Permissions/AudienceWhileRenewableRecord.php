<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Contracts\PeopleSets\PeopleSetOfDocument;
use App\Contracts\PeopleSets\PeopleSetWhileRenewable;
use App\Models\Documents\Document;

/**
 * A record for a set of people whose set is read as a document's audience is (docs/design.md CNT-1, CNT-7,
 * CERT-6, CERT-7): a document, which the holders of a certification read while their holding is current, due for
 * renewal or expired, so that a member whose certification has just run out still reads the tool's procedure
 * while they renew it, and which the people registered for a session of a program it goes with read by its programs.
 * The permission function asks the set's longer reading ({@see PeopleSetWhileRenewable}), or its reading with the
 * document ({@see PeopleSetOfDocument}), for such a record, and the plain one for any other.
 */
interface AudienceWhileRenewableRecord extends AudienceRecord
{
    /**
     * The document whose audience the record is for; null where none is known, which a set read with its
     * document holds nobody for.
     */
    public function audienceDocument(): ?Document;
}
