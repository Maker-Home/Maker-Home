<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerOutsideMethod;
use App\Http\Resources\Memberships\Money;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditPayoutOrder;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * An order to pay a person's credit out to them outside the system, as the API gives it (docs/design.md
 * PAY-41): the amount, how it is paid, the note, and whether it was confirmed. The credit is spent when it
 * is confirmed, and not before. Every field is the payer's money (D187), and who ordered and who confirmed
 * it are the admin class (SEC-10).
 */
final readonly class LedgerPayoutOrder implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The order's id.
     * @param  PublicId  $payerId  The person whose credit is paid out.
     * @param  Money  $amount  How much.
     * @param  LedgerOutsideMethod  $method  How it is paid.
     * @param  ?string  $note  The note; null for none.
     * @param  \DateTimeInterface  $orderedAt  When it was ordered.
     * @param  ?\DateTimeInterface  $confirmedAt  When it was confirmed as made; null while it waits.
     * @param  ?PublicId  $orderedByPersonId  The admin who ordered it.
     * @param  ?PublicId  $confirmedByPersonId  The admin who confirmed it; null while it waits.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public PublicId $payerId,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public Money $amount,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public LedgerOutsideMethod $method,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?string $note,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public \DateTimeInterface $orderedAt,
        #[Visibility(VisibilityClass::Money)] #[AlwaysPresent] public ?\DateTimeInterface $confirmedAt,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $orderedByPersonId,
        #[Visibility(VisibilityClass::Admin)] public ?PublicId $confirmedByPersonId,
    ) {}

    /**
     * The answer for an order.
     *
     * @param  CreditPayoutOrder  $order  The order.
     * @param  PublicId  $payerId  Its payer's public id.
     * @param  PublicId  $orderedBy  The public id of the admin who ordered it.
     * @param  ?CreditPayout  $payout  Its confirmation; null while it waits.
     * @param  ?PublicId  $confirmedBy  The public id of the admin who confirmed it.
     */
    public static function of(CreditPayoutOrder $order, PublicId $payerId, PublicId $orderedBy, ?CreditPayout $payout, ?PublicId $confirmedBy): self
    {
        return new self($order->publicId(), $payerId, new Money($order->amount, $order->currency), $order->method, $order->note, $order->created_at, $payout?->created_at, $orderedBy, $confirmedBy);
    }

    /**
     * The person whose credit is paid out.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->payerId;
    }
}
