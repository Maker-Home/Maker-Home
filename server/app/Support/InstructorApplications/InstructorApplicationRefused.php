<?php

declare(strict_types=1);

namespace App\Support\InstructorApplications;

use App\Support\Refusal;

/**
 * A refusal part way through accepting an instructor application (docs/design.md EVT-41), thrown so the
 * whole transaction is undone, the certification made for the program among it, and caught to answer the
 * refusal.
 */
final class InstructorApplicationRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
