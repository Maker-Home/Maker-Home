<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * A caller's relationship to a record, through which a permission is held for that record
 * (docs/design.md PRM-15, SEC-10): the catalogue `x-catalogues.relationships`.
 */
enum Relationship: string
{
    /** The record is the caller's own (SEC-10). */
    case Own = 'own';

    /** The caller is the payer of the household the record's person is in (PRM-15). */
    case Payer = 'payer';

    /**
     * The caller is another adult on the account of the household the record's person is in (PRM-15,
     * D142).
     */
    case HouseholdAdult = 'householdAdult';

    /**
     * The caller is on the account of the household the record's person is in and is not known to be an
     * adult: under 18, or with no date of birth on record (PRM-15, D187, R75).
     */
    case HouseholdUnder18 = 'householdUnder18';

    /** The caller is a guardian on record of the record's person, who is under 18 (PRM-15, AGE-8). */
    case Guardian = 'guardian';

    /**
     * The caller is under 18 and the record's person is their guardian on record (PRM-15, AGE-8, D186).
     */
    case Child = 'child';

    /** The caller holds a role the queue is given to (QUE-1). */
    case QueueRole = 'queueRole';
}
