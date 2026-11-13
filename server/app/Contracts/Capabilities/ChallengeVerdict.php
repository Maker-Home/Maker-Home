<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * Whether an answer to a challenge passed (docs/design.md SEC-15).
 */
final readonly class ChallengeVerdict
{
    /**
     * @param  bool  $passed  Whether the caller passed.
     * @param  ?string  $reason  Why not, in words, when they did not.
     */
    public function __construct(
        public bool $passed,
        public ?string $reason = null,
    ) {}
}
