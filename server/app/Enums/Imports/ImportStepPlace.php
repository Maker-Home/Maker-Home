<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Where the step that settles a line of an import run is done (MIG-3): here, on the page of the record or the
 * person the line names, or at the record in the source's own system.
 */
enum ImportStepPlace: string
{
    /** On the page here of the record the line names, or of its person where it names no record. */
    case Here = 'here';

    /** At the record in the source's own system, whose address the line gives where the source's plugin gives one. */
    case Source = 'source';
}
