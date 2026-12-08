<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Services\Memberships\FirstTermStarts;
use App\Support\Refusal;

/**
 * A refusal met inside the transaction that starts a first term (docs/design.md MEM-24): thrown so what the
 * start wrote already is undone with it, and caught by {@see FirstTermStarts},
 * which answers the refusal. It never leaves the memberships part.
 */
final class FirstTermRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  Why it was refused.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
