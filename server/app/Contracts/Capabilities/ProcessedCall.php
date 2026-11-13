<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a receiver did with a call (docs/design.md INT-9).
 */
final readonly class ProcessedCall
{
    /**
     * @param  string  $summary  What it did, in words that carry no secret and nothing personal, for the log.
     */
    public function __construct(public string $summary) {}
}
