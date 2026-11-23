<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Why a person's age keeps them out of the website directory, whatever they chose (docs/design.md DIR-1,
 * D231): the website directory shows nothing of a member under 18, or of one with no date of birth on record.
 * It is worked out from the date of birth each time it is read, so the day a person turns 18, or their
 * date of birth is recorded, they show as they chose with nothing to do again.
 */
enum WebsiteDirectoryAgeReason: string
{
    /** No date of birth is on record: adding it lets them be listed. */
    case NoDateOfBirth = 'noDateOfBirth';

    /** They are under 18: the website directory shows members from 18. */
    case Under18 = 'under18';
}
