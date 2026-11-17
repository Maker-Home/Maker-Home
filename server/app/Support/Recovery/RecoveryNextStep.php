<?php

declare(strict_types=1);

namespace App\Support\Recovery;

use App\Enums\Recovery\RecoveryNextStepType;

/**
 * What comes next for an open case, and on which day (docs/design.md PAY-26), worked out when it is read.
 */
final readonly class RecoveryNextStep
{
    /**
     * @param  RecoveryNextStepType  $type  What comes next.
     * @param  string  $on  The day it comes, `Y-m-d` in the organization's time zone; a day passed for a contact still owed.
     */
    public function __construct(
        public RecoveryNextStepType $type,
        public string $on,
    ) {}
}
