<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A form asking for a challenge (docs/design.md SEC-15).
 */
final readonly class ChallengeRequest
{
    /**
     * @param  string  $formName  Which form, by the core's own name for it.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function (SEC-54).
     */
    public function __construct(
        public string $formName,
        public string $callerAddress,
    ) {}
}
