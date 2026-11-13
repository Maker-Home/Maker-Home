<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * What a walk of the trail's chain found (docs/design.md AUD-6).
 */
final readonly class ChainVerdict
{
    /**
     * @param  int  $entriesChecked  How many entries were read.
     * @param  ?int  $brokenAt  The place of the first broken link; null when the chain is whole.
     * @param  ?string  $reason  What is wrong there.
     */
    public function __construct(
        public int $entriesChecked,
        public ?int $brokenAt = null,
        public ?string $reason = null,
    ) {}

    /**
     * Whether every link held.
     */
    public function isWhole(): bool
    {
        return $this->brokenAt === null;
    }
}
