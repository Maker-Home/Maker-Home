<?php

declare(strict_types=1);

namespace App\Support\Joining;

use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Starting to join was refused after an earlier purchase was let go (docs/design.md MEM-4, SEC-13):
 * thrown inside the join's own transaction so the earlier purchase stays open, and caught by the joining
 * part, which answers the refusal. It never leaves that part.
 */
final class JoiningRefused extends \RuntimeException
{
    /**
     * @param  Refusal|RefusalResponse  $refusal  What was refused.
     */
    public function __construct(public readonly Refusal|RefusalResponse $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->refusal->devMessage);
    }
}
