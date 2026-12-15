<?php

declare(strict_types=1);

namespace App\Support\Closures;

use App\Enums\Closures\ClosureSessionAction;

/**
 * What the board chose for one session of a closure's period (docs/design.md EVT-27): the session, by its
 * public id, and whether it is canceled or its instructors are asked.
 */
final readonly class ClosureSessionChoice
{
    /**
     * @param  string  $sessionId  The session's public id, as sent.
     * @param  ClosureSessionAction  $action  What is done to it.
     */
    public function __construct(
        public string $sessionId,
        public ClosureSessionAction $action,
    ) {}
}
