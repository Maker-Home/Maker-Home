<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Support\Refusal;

/**
 * A change of a membership's plan was refused part way (docs/design.md MEM-7, PAY-40): thrown inside the
 * change's own transaction so the change, its invoice and its charge's order are undone together, and
 * caught by the memberships part, which answers the refusal. It never leaves that part.
 */
final class PlanChangeRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
