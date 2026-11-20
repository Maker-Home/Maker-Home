<?php

declare(strict_types=1);

namespace App\Support\Areas;

use App\Support\Refusal;

/**
 * Moving what is inside an area as it is retired was refused part way (docs/design.md ACC-29): thrown
 * inside the retiring's own transaction so every move made before it is undone with the retiring, and
 * caught by the areas part, which answers the refusal. It never leaves that part.
 */
final class RetireRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
