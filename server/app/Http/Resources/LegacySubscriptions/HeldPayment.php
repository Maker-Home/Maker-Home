<?php

declare(strict_types=1);

namespace App\Http\Resources\LegacySubscriptions;

use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A payment a payment company took for a subscription it runs itself that matched no member here, held
 * whole for the treasurer (PAY-55, QUE-3): a task of the list of unmatched
 * payments while it is neither assigned nor given back. Its amount, when it was taken and the payer's
 * email address at the company tell the treasurer whose it is.
 */
#[Example(['id' => 'Bs5kD8tL', 'pluginId' => 'Pm3xR7cV', 'subscriptionReference' => 'sub_sample_8812', 'paymentReference' => 'pay_sample_4471', 'receivedAt' => '2030-05-04T18:30:00Z', 'payerEmail' => 'payer@example.org', 'reason' => 'matchesNobody', 'givenBackAt' => null])]
final readonly class HeldPayment
{
    /**
     * @param  PublicId  $id  The held payment's id.
     * @param  PublicId  $pluginId  The plugin whose payment company took it.
     * @param  string  $subscriptionReference  The payment company's own id for the subscription.
     * @param  string  $paymentReference  The payment company's own id for the payment.
     * @param  Money  $amount  What was taken.
     * @param  \DateTimeInterface  $receivedAt  When it was taken, by the payment company's own time.
     * @param  ?string  $payerEmail  The payer's email address at the payment company; null where it gave none.
     * @param  HeldPaymentReason  $reason  Why it is held.
     * @param  ?HeldPaymentAssignment  $assignment  The membership an admin gave it to and the payment it became; null while it is not assigned.
     * @param  ?\DateTimeInterface  $givenBackAt  When the payment company gave it back to the payer; null where it did not.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $pluginId,
        public string $subscriptionReference,
        public string $paymentReference,
        public Money $amount,
        public \DateTimeInterface $receivedAt,
        public ?string $payerEmail,
        public HeldPaymentReason $reason,
        public ?HeldPaymentAssignment $assignment,
        public ?\DateTimeInterface $givenBackAt,
    ) {}
}
