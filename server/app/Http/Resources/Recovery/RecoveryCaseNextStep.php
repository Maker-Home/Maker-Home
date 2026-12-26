<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Enums\Contract\StringFormat;
use App\Enums\Recovery\RecoveryNextStepType;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Recovery\RecoveryNextStep;

/**
 * What comes next for an open case of a failed payment, and on which day (PAY-26), as the
 * API gives it: worked out when the case is read.
 */
#[Example(['type' => 'retry', 'on' => '2030-05-07'])]
final readonly class RecoveryCaseNextStep
{
    /**
     * @param  RecoveryNextStepType  $type  What comes next.
     * @param  string  $on  The day it comes, in the organization's time zone; a day passed for a personal contact still owed.
     */
    public function __construct(
        public RecoveryNextStepType $type,
        #[Format(StringFormat::Date)] public string $on,
    ) {}

    /**
     * The answer for what comes next.
     *
     * @param  RecoveryNextStep  $step  What comes next.
     */
    public static function of(RecoveryNextStep $step): self
    {
        return new self($step->type, $step->on);
    }
}
