<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Models\Ledger\InvoiceLine;

/**
 * A handler of a paid line threw (decision 11 of the plan): the payment is recorded again without any
 * handler, as a payment and a credit to the payer awaiting a decision. It carries the line whose handler
 * threw, whose words say what could not be completed (PAY-24), and what the handler threw.
 */
final class PaidLineHandlerFailed extends \RuntimeException
{
    /**
     * @param  InvoiceLine  $invoiceLine  The line whose handler threw; named so, since an exception's own `line` is where it was thrown.
     * @param  string  $message  What happened, for the log.
     * @param  ?\Throwable  $previous  What the handler threw.
     */
    public function __construct(public readonly InvoiceLine $invoiceLine, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
