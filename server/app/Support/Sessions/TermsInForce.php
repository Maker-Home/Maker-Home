<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Services\Sessions\SessionTermsReader;

/**
 * Terms for registering and canceling in force (EVT-7, EVT-44, P6): what a record states,
 * or the organization's setting where it states none, worked out by the one reader of the terms
 * ({@see SessionTermsReader}) and never stored.
 */
final readonly class TermsInForce
{
    /**
     * @param  int  $registrationClosesSecondsBefore  How many seconds before the session starts registration closes.
     * @param  ?int  $pricingLevelChangeSecondsBefore  Until how many seconds before the session starts a person changes their pricing level; null where a person may not.
     * @param  int  $cancelSecondsBefore  The seconds before the session starts until which a cancel gives back everything.
     * @param  int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid.
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline keeps the materials fee whole.
     */
    public function __construct(
        public int $registrationClosesSecondsBefore,
        public ?int $pricingLevelChangeSecondsBefore,
        public int $cancelSecondsBefore,
        public int $cancellationFeePercent,
        public bool $keepsMaterialsFee,
    ) {}
}
