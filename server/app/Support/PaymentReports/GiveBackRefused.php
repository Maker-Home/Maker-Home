<?php

declare(strict_types=1);

namespace App\Support\PaymentReports;

use App\Services\PaymentReports\OwnCancelGiveBacks;
use App\Support\Refusal;

/**
 * A refusal of a person's own cancel's give-back ({@see OwnCancelGiveBacks}), thrown so that everything the
 * cancel wrote is undone, and caught by the part that cancels, which answers the refusal.
 */
final class GiveBackRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  What the caller is answered.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
