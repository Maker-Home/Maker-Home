<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * The age saved on a person whose date of birth is not known (docs/design.md AGR-8, MEM-22): the answer
 * given at onboarding to whether they are 18 or older. A date of birth, where one is on record, is read in
 * its place.
 */
enum StatedAge: string
{
    /** 18 or older. */
    case Adult = 'adult';

    /** Under 18. */
    case Under18 = 'under18';
}
