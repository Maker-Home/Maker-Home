<?php

declare(strict_types=1);

namespace App\Support\Closures;

use App\Support\Refusal;

/**
 * Thrown inside the transaction that declares a closure when one of its events cannot be canceled, so the
 * closure and every cancel made before it are rolled back, and caught outside it to answer the refusal
 * (docs/design.md EVT-27).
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
