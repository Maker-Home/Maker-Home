<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Sessions\TermsInForce;

/**
 * The organization's own terms for registering and canceling and whether its classes ask for reviews
 * (EVT-7, EVT-44, EVT-47, ADM-21): its settings, read at each read, in the shape of a
 * session's terms in force. A program or a session that states none follows them, and a new program starts
 * from them.
 */
#[Example(['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => false, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 100, 'keepsMaterialsFee' => false, 'reviewsAsked' => true])]
final readonly class OrganizationSessionTerms
{
    /**
     * @param  int  $registrationClosesSecondsBefore  How many seconds before a session starts registration closes; 0 at the start.
     * @param  bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration at all.
     * @param  int  $cancelSecondsBefore  The seconds before a session starts until which a cancel gives back everything.
     * @param  int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid.
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline gives back nothing of the materials fee.
     * @param  bool  $reviewsAsked  Whether a class asks the people checked in for a review once its attendance is handed in.
     * @param  ?int  $pricingLevelChangeSecondsBefore  Until how many seconds before a session starts a person changes the pricing level of their own registration; left out where no change is allowed.
     */
    public function __construct(
        public int $registrationClosesSecondsBefore,
        public bool $pricingLevelChangeAllowed,
        public int $cancelSecondsBefore,
        public int $cancellationFeePercent,
        public bool $keepsMaterialsFee,
        public bool $reviewsAsked,
        #[MayBeLeftOut] public ?int $pricingLevelChangeSecondsBefore = null,
    ) {}

    /**
     * The answer of the organization's terms.
     *
     * @param  TermsInForce  $terms  The settings' terms, as the one reader of the terms works them out.
     * @param  bool  $reviewsAsked  Whether a class asks for reviews, as the setting says.
     */
    public static function of(TermsInForce $terms, bool $reviewsAsked): self
    {
        return new self($terms->registrationClosesSecondsBefore, $terms->pricingLevelChangeSecondsBefore !== null, $terms->cancelSecondsBefore, $terms->cancellationFeePercent, $terms->keepsMaterialsFee, $reviewsAsked, $terms->pricingLevelChangeSecondsBefore);
    }
}
