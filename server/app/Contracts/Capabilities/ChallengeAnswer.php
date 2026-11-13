<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What a caller sent back for a challenge (docs/design.md SEC-15).
 */
final readonly class ChallengeAnswer
{
    /**
     * @param  string  $challengeId  The challenge it answers.
     * @param  string  $response  The answer as the page sent it.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function (SEC-54).
     */
    public function __construct(
        public string $challengeId,
        public string $response,
        public string $callerAddress,
    ) {}
}
