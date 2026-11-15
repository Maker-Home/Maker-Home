<?php

declare(strict_types=1);

namespace App\Support\Services;

use App\Support\Refusal;

/**
 * A take of an extra service was refused part way (docs/design.md SVC-2): thrown inside the take's own
 * transaction so the holding, its invoice and its unit's hold are undone together, and caught by the
 * holdings part, which answers the refusal. It never leaves that part.
 */
final class TakeRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
