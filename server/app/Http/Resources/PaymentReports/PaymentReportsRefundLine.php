<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * What a refund gives back of one line its payment paid, as the API gives it (PAY-10,
 * PAY-69): the line and the amount, tax included.
 */
#[Example(['lineId' => 'Ug3wK7bN'])]
final readonly class PaymentReportsRefundLine
{
    /**
     * @param  PublicId  $lineId  The line.
     * @param  Money  $amount  What goes back of it, tax included.
     */
    public function __construct(
        public PublicId $lineId,
        public Money $amount,
    ) {}
}
