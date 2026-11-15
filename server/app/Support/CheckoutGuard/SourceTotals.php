<?php

declare(strict_types=1);

namespace App\Support\CheckoutGuard;

/**
 * What one source has counted in some minutes (docs/design.md SEC-12): the checkouts it started that the
 * guard let begin, and the declines among the outcomes noted.
 */
final readonly class SourceTotals
{
    /**
     * @param  int  $starts  The checkouts started, from 0.
     * @param  int  $declines  The outcomes that were declines, from 0.
     */
    public function __construct(
        public int $starts,
        public int $declines,
    ) {}
}
