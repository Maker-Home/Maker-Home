<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Which type of import run a run is (docs/design.md MIG-3, MIG-6): one that reads the whole source and
 * compares, or one that brings what changed at the source since a moment.
 */
enum ImportRunType: string
{
    /** Reads every record the source gives, lists what is here that the source no longer gives, and ends with the comparison. */
    case Full = 'full';

    /** Brings what changed at the source since the newest finished run, lists nothing as gone and compares nothing. */
    case Incremental = 'incremental';
}
