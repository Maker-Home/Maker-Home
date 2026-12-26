<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Sessions\TermsInForce;

/**
 * The terms for registering and canceling in force on a session or a program (EVT-3, EVT-7,
 * EVT-8, EVT-44, P6): what the record states, or the organization's setting where it states none, worked out at
 * each answer, so a client draws what applies without reading a setting. A session's also give the two
 * moments they fall on by its start, which a move moves with it: what holds for a registration after a move
 * is its own answer (EVT-8).
 */
#[Example(['registrationClosesSecondsBefore' => 0, 'pricingLevelChangeAllowed' => true, 'cancelSecondsBefore' => 86400, 'cancellationFeePercent' => 50, 'keepsMaterialsFee' => true, 'pricingLevelChangeSecondsBefore' => 86400, 'fullRefundUntil' => '2030-05-10T18:00:00Z', 'registrationClosesAt' => '2030-05-11T18:00:00Z'])]
final readonly class EffectiveTerms
{
    /**
     * @param  int  $registrationClosesSecondsBefore  How many seconds before the session starts registration closes; 0 at the start.
     * @param  bool  $pricingLevelChangeAllowed  Whether a person changes the pricing level of their own registration at all.
     * @param  int  $cancelSecondsBefore  The seconds before the session starts until which a cancel gives back everything.
     * @param  int  $cancellationFeePercent  The cancellation fee after that, in whole percent of what was paid.
     * @param  bool  $keepsMaterialsFee  Whether a person's cancel after the full-refund deadline gives back nothing of the materials fee.
     * @param  ?int  $pricingLevelChangeSecondsBefore  Until how many seconds before the session starts a person changes the pricing level of their own registration; left out where no change is allowed.
     * @param  ?\DateTimeInterface  $fullRefundUntil  The moment the full refund ends, the session's cancellation deadline: its start less the seconds of the full refund. Left out of a program's answer.
     * @param  ?\DateTimeInterface  $registrationClosesAt  When registration closes: the session's start less the seconds before it. Left out of a program's answer.
     */
    public function __construct(
        public int $registrationClosesSecondsBefore,
        public bool $pricingLevelChangeAllowed,
        public int $cancelSecondsBefore,
        public int $cancellationFeePercent,
        public bool $keepsMaterialsFee,
        #[MayBeLeftOut] public ?int $pricingLevelChangeSecondsBefore = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $fullRefundUntil = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $registrationClosesAt = null,
    ) {}

    /**
     * The answer of terms in force.
     *
     * @param  TermsInForce  $terms  The terms, as the one reader of the terms works them out.
     * @param  ?\DateTimeInterface  $fullRefundUntil  A session's cancellation deadline; null for a program.
     * @param  ?\DateTimeInterface  $registrationClosesAt  When a session's registration closes; null for a program.
     */
    public static function of(TermsInForce $terms, ?\DateTimeInterface $fullRefundUntil = null, ?\DateTimeInterface $registrationClosesAt = null): self
    {
        return new self($terms->registrationClosesSecondsBefore, $terms->pricingLevelChangeSecondsBefore !== null, $terms->cancelSecondsBefore, $terms->cancellationFeePercent, $terms->keepsMaterialsFee, $terms->pricingLevelChangeSecondsBefore, $fullRefundUntil, $registrationClosesAt);
    }
}
