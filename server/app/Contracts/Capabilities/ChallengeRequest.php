<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ChallengeForm;

/**
 * A form asking for a challenge (docs/design.md SEC-15).
 */
final readonly class ChallengeRequest
{
    /**
     * @param  ChallengeForm  $form  The type of form it is drawn on, which its answer passes for alone.
     * @param  string  $callerAddress  The caller's address, from the one caller-address function (SEC-54).
     */
    public function __construct(
        public ChallengeForm $form,
        public string $callerAddress,
    ) {}
}
