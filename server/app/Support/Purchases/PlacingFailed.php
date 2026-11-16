<?php

declare(strict_types=1);

namespace App\Support\Purchases;

/**
 * Placing a purchase failed, and the transaction it was placed in is rolled back whole (docs/design.md
 * PAY-2): what the type or the steps after it threw, on a try that was not the last, so the recording of
 * the charge is tried again; or, for a purchase with nothing to pay, why it could not be given, so nothing
 * of it is kept. It carries what was thrown, and never the words of a database's failure.
 */
final class PlacingFailed extends \RuntimeException
{
    /**
     * @param  string  $message  What failed, for the log.
     * @param  ?PurchaseNotGiven  $notGiven  Why a purchase with nothing to pay could not be given; null where placing threw.
     * @param  ?\Throwable  $previous  What was thrown.
     */
    public function __construct(string $message, public readonly ?PurchaseNotGiven $notGiven = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
