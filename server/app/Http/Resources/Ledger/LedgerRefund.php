<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\Refund;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A refund of a payment, as the API gives it (PAY-10, PAY-11): what it gave back, why and
 * when, the dispute it answers, and what of it neither the payment's lines nor its credit could take.
 * Every field is the payer's money (PRM-15).
 */
#[Example(['id' => 'Bs5kD8tL', 'reason' => 'Class canceled for lack of an instructor.', 'createdAt' => '2030-01-15T14:05:00Z', 'givenBackOn' => null, 'disputeId' => null])]
final readonly class LedgerRefund implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The refund's id.
     * @param  Money  $amount  What it gave back in all, tax included: of the lines, of the payment's credit, and what neither could take.
     * @param  string  $reason  Why.
     * @param  \DateTimeInterface  $createdAt  When it was recorded.
     * @param  ?string  $givenBackOn  The day the money went back, in the organization's time zone, where an admin recorded it by hand; null otherwise.
     * @param  ?PublicId  $disputeId  The dispute it answers: one the payer lost, or one the admin named; null for none.
     * @param  Money  $unappliedAmount  What of it neither the lines the payment paid nor the credit it left could take, as when a payment refunded whole is then lost in a dispute: money gone that paid for nothing here.
     * @param  PublicId  $payerId  The payment's payer, whose money it is.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public string $reason,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] #[Format(StringFormat::Date)] public ?string $givenBackOn,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?PublicId $disputeId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $unappliedAmount,
        private PublicId $payerId,
    ) {}

    /**
     * The answer for a refund.
     *
     * @param  Refund  $refund  The refund.
     * @param  int  $amount  What it gave back in all, in minor units.
     * @param  string  $currency  The payment's currency.
     * @param  ?PublicId  $disputeId  The dispute it answers; null for none.
     * @param  PublicId  $payerId  The payment's payer.
     */
    public static function of(Refund $refund, int $amount, string $currency, ?PublicId $disputeId, PublicId $payerId): self
    {
        return new self($refund->publicId(), new Money($amount, $currency), $refund->reason, $refund->created_at, $refund->given_back_on, $disputeId, new Money($refund->unapplied_amount, $currency), $payerId);
    }

    /** The payment's payer. */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->payerId;
    }
}
