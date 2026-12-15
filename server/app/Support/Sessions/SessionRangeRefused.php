<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Support\Refusal;

/**
 * A refusal of one session of a range (docs/design.md EVT-15): thrown inside the change that cancels or moves
 * the range, so every session it changed already is undone with it, and caught by the part that changes the
 * range, which answers the refusal. It never leaves the events part.
 */
final class SessionRangeRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  Why the session was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
