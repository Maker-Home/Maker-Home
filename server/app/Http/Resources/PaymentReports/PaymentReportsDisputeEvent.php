<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Enums\Integrations\PaymentDisputeStatus;
use App\Http\Resources\Memberships\Money;

/**
 * One report of where a dispute stands, as the API gives it (docs/design.md PAY-11): opened, won or lost,
 * when, by the payment company, and the amount it named.
 */
final readonly class PaymentReportsDisputeEvent
{
    /**
     * @param  PaymentDisputeStatus  $status  Where the report said it stands.
     * @param  \DateTimeInterface  $at  When it came to stand so, by the payment company.
     * @param  ?Money  $amount  The amount the report named; null where it named none.
     */
    public function __construct(
        public PaymentDisputeStatus $status,
        public \DateTimeInterface $at,
        public ?Money $amount,
    ) {}
}
