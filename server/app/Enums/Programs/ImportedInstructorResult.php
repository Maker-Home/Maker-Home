<?php

declare(strict_types=1);

namespace App\Enums\Programs;

/**
 * What an import's addition of a person to a class's list of instructors did (CERT-11, MIG-6); an addition
 * that is refused answers its refusal instead: a retired program's, an event's or a deleted certification's.
 */
enum ImportedInstructorResult: string
{
    /** They were granted the class's certification for its teachers, a new holding or a new grant on one that expired or lapsed, and are on its list. */
    case Granted = 'granted';

    /** They were on its list already, holding its certification in a state that counts, and are left as they are. */
    case Listed = 'listed';
}
