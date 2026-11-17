<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Support\Refusal;

/**
 * Assigning a membership to be paid was refused part way (docs/design.md MEM-11): thrown inside the
 * assignment's own transaction so the membership and its invoice are undone together, and caught by the
 * memberships part, which answers the refusal. It never leaves that part.
 */
final class AssignmentRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
