<?php

declare(strict_types=1);

namespace App\Http\Resources\Payments;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One line of an invoice a charge pays, as the API gives it (PAY-33, PAY-34): the invoice,
 * the line and what the charge pays of it.
 */
#[Example(['invoiceId' => 'Zr2gY6nB', 'lineId' => 'Ug3wK7bN'])]
final readonly class PaymentsChargeLine
{
    /**
     * @param  PublicId  $invoiceId  The invoice the line is on.
     * @param  PublicId  $lineId  The line.
     * @param  Money  $amount  What the charge pays of it.
     */
    public function __construct(
        public PublicId $invoiceId,
        public PublicId $lineId,
        public Money $amount,
    ) {}
}
