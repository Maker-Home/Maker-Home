<?php

declare(strict_types=1);

namespace App\Support\Access;

/**
 * What one access check came to (docs/design.md ACC-8): the decider's answer and the two lines a reader
 * shows for it. It holds nothing of what was scanned.
 */
final readonly class AccessCheckOutcome
{
    /**
     * @param  AccessAnswer  $answer  The decider's answer.
     * @param  AccessLines  $lines  The words for it.
     */
    public function __construct(
        public AccessAnswer $answer,
        public AccessLines $lines,
    ) {}
}
