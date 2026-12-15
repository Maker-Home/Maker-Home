<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Services\Sessions\SessionTermsReader;

/**
 * Terms for registering and canceling in force (docs/design.md EVT-7, EVT-44, P6): what a record states,
 * or the organization's setting where it states none, worked out by the one reader of the terms
 * ({@see SessionTermsReader}) and never stored.
 */
final readonly class TermsInForce
{
    /**
     * @param  int  $registrationClosesHoursBefore  How many hours before the session starts registration closes.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before the session starts a person changes their pricing level; null where a person may not.
     * @param  int  $cancelHoursBefore  The hours before the session starts until which a cancel gives back everything.
     * @param  int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid.
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee whole.
     */
    public function __construct(
        public int $registrationClosesHoursBefore,
        public ?int $pricingLevelChangeHoursBefore,
        public int $cancelHoursBefore,
        public int $cancellationFeePercent,
        public bool $keepsMaterialsFee,
    ) {}
}
