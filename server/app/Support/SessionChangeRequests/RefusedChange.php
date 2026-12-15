<?php

declare(strict_types=1);

namespace App\Support\SessionChangeRequests;

use App\Support\Refusal;

/**
 * The move or the cancel an approval makes was refused, so the transaction that marked the request
 * approved is undone and nothing is changed (docs/design.md EVT-11). Thrown inside that transaction and
 * caught just outside it, where the refusal is the answer.
 */
final class RefusedChange extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal of the move or the cancel.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
