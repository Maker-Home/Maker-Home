<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Support\Refusal;

/**
 * A refusal of the areas a plan grants (docs/design.md MEM-3): thrown inside the transaction that makes or
 * changes the plan, so its facts written already are undone with it, and caught by the plans' service,
 * which answers the refusal. It never leaves the memberships part.
 */
final class PlanRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  Why the plan was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
