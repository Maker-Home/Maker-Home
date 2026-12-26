<?php

declare(strict_types=1);

namespace App\Http\Resources\Ledger;

use App\Enums\Contract\StringFormat;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Ledger\LedgerReferences;
use App\Support\Ledger\PaidShare;
use App\Support\PublicId;

/**
 * What one payment paid of an invoice, as the API gives it (PAY-5): the payment, its
 * reference, how and when it was made, and how much of this invoice it paid.
 */
#[Example(['paymentId' => 'Kq7m8sHd', 'reference' => 'PAY-KQ7M8S', 'method' => 'plugin', 'receivedOn' => '2030-05-04'])]
final readonly class LedgerInvoicePayment
{
    /**
     * @param  PublicId  $paymentId  The payment's id.
     * @param  string  $reference  The payment's short reference, as its receipt names it.
     * @param  LedgerPaymentMethod  $method  How it was made.
     * @param  string  $receivedOn  The day it was received.
     * @param  Money  $amount  What it paid of this invoice.
     */
    public function __construct(
        public PublicId $paymentId,
        public string $reference,
        public LedgerPaymentMethod $method,
        #[Format(StringFormat::Date)] public string $receivedOn,
        public Money $amount,
    ) {}

    /**
     * The answer for a payment's share of an invoice.
     *
     * @param  PaidShare  $share  The share.
     */
    public static function of(PaidShare $share): self
    {
        $payment = $share->payment;

        return new self($payment->publicId(), LedgerReferences::of($payment->public_id), $payment->method, $payment->received_on, new Money($share->amount, $payment->currency));
    }
}
