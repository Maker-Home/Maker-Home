<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Support\Refusal;

/**
 * The import source refused a read (docs/design.md MIG-3): the run cannot go on, and fails with the
 * source's own words. Thrown out of the reading so a dry run's work is undone, caught by the run.
 */
final class SourceRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What the source answered.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->message);
    }
}
