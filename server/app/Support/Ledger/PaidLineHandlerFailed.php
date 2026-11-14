<?php

declare(strict_types=1);

namespace App\Support\Ledger;

/**
 * A handler of a paid line threw (decision 11 of the plan): the payment is recorded again without any
 * handler, as a payment and a credit to the payer awaiting a decision. It carries what the handler threw.
 */
final class PaidLineHandlerFailed extends \RuntimeException {}
