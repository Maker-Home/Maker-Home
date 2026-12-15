<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Support\Refusal;

/**
 * An instructor's scheduling of a class was refused part way (docs/design.md EVT-11): thrown inside its
 * own transaction, once the class is made, so the class and everything written with it are undone
 * together, and caught by the events part, which answers the refusal. It never leaves that part.
 */
final class SessionSchedulingRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
