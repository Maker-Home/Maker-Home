<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Support\Refusal;

/**
 * Thrown inside the transaction that makes a message to a session's registrants when any step of it is
 * refused, so the list and the broadcast made before it are rolled back, and caught outside it to answer the
 * refusal (docs/design.md EVT-11, MSG-4).
 */
final class SessionMessageRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal to answer.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
