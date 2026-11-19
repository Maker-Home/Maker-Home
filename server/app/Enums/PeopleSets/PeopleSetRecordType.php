<?php

declare(strict_types=1);

namespace App\Enums\PeopleSets;

/**
 * The type of record a set of people is chosen with (docs/design.md MSG-3, CNT-1, SLK-4): the plan, role,
 * certification, event or course whose id the set names.
 */
enum PeopleSetRecordType: string
{
    /** A membership plan. */
    case Plan = 'plan';

    /** A role. */
    case Role = 'role';

    /** A certification. */
    case Certification = 'certification';

    /** An event. */
    case Event = 'event';

    /** A course. */
    case Course = 'course';
}
