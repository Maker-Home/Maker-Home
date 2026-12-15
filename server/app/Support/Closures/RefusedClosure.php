<?php

declare(strict_types=1);

namespace App\Support\Closures;

use App\Support\Refusal;

/**
 * Thrown inside the transaction that declares or lifts a closure when one of its sessions cannot be canceled
 * or its announcement cannot be written, so the closure, its announcement and every cancel made before it
 * are rolled back, and caught outside it to answer the refusal (docs/design.md EVT-27).
 */
final class RefusedClosure extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal to answer.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
