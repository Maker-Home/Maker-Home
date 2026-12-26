<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Enums\Integrations\SubscriptionReportType;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * One report a payment company made of a subscription it runs itself, as it is kept in the subscription's
 * history (PAY-53, PAY-56): its type, the payment, the company's status and the refund it
 * names, the amount and interval it gives, and the company's own time of it. A row of a subscription's
 * history, which is that subscription's payer's money.
 */
#[Example(['id' => 'Bs5kD8tL', 'type' => 'paymentReceived', 'paymentReference' => 'pay_sample_4471', 'providerStatus' => 'Completed', 'refundReference' => null, 'intervalMonths' => 1, 'reportedAt' => '2030-05-04T18:30:00Z'])]
final readonly class LegacySubscriptionReport
{
    /**
     * @param  PublicId  $id  The report's id.
     * @param  SubscriptionReportType  $type  What it reports.
     * @param  ?string  $paymentReference  The payment company's own id for the payment it is about; null for a report of no payment.
     * @param  ?string  $providerStatus  The payment company's own word for the status; null where it gives none.
     * @param  ?string  $refundReference  The payment company's own id for the refund, for a report of one; null otherwise.
     * @param  ?Money  $amount  The amount it gives; null where it gives none.
     * @param  ?int  $intervalMonths  The months it says each payment is for; null where it says none.
     * @param  \DateTimeInterface  $reportedAt  When it happened, by the payment company's own time.
     */
    public function __construct(
        public PublicId $id,
        public SubscriptionReportType $type,
        public ?string $paymentReference,
        public ?string $providerStatus,
        public ?string $refundReference,
        public ?Money $amount,
        public ?int $intervalMonths,
        public \DateTimeInterface $reportedAt,
    ) {}
}
