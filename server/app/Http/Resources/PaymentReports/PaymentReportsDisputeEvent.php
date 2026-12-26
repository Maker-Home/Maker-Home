<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Enums\Integrations\PaymentDisputeState;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;

/**
 * One report of where a dispute stands, as the API gives it (PAY-11): opened, won or lost,
 * when, by the payment company, and the amount it named.
 */
#[Example(['state' => 'opened', 'at' => '2030-05-04T18:30:00Z'])]
final readonly class PaymentReportsDisputeEvent
{
    /**
     * @param  PaymentDisputeState  $state  Where the report said it stands.
     * @param  \DateTimeInterface  $at  When it came to stand so, by the payment company.
     * @param  ?Money  $amount  The amount the report named; null where it named none.
     */
    public function __construct(
        public PaymentDisputeState $state,
        public \DateTimeInterface $at,
        public ?Money $amount,
    ) {}
}
