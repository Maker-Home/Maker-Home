<?php

declare(strict_types=1);

namespace App\Enums\Accounting;

/**
 * The types of record of money posted to the books (docs/design.md PAY-15, QBO-3, QBO-8): each is posted
 * once it is recorded, and a void takes back what its record posted.
 */
enum AccountingRecordType: string
{
    /** A payment on the ledger: by cash, check or transfer, or through a payment company whose sales are posted. */
    case Payment = 'payment';

    /** A refund of such a payment. */
    case Refund = 'refund';

    /** A move of members' credit: spent on a line, left over from one, given back by a void, or paid out. */
    case CreditMove = 'creditMove';

    /** A sale a payment company's register or invoice took, read in. */
    case ExternalSale = 'externalSale';

    /** What was given back of such a sale. */
    case ExternalSaleRefund = 'externalSaleRefund';

    /** A person payment or a person reimbursed, recorded (INS-6): its pay and its reimbursements. */
    case PersonPayment = 'personPayment';

    /** The void of such a payment. */
    case PersonPaymentVoid = 'personPaymentVoid';

    /** A reimbursement given as credit: an expense against the liability for members' credit. */
    case ReimbursementCredit = 'reimbursementCredit';

    /** The void of such a credit. */
    case ReimbursementCreditVoid = 'reimbursementCreditVoid';

    /** A payout of a payment company whose sales are posted (QBO-8): its fees and disputes, and its net to the bank. */
    case Payout = 'payout';

    /** The type a void takes back; null for a type that is no void. */
    public function voided(): ?self
    {
        return match ($this) {
            self::PersonPaymentVoid => self::PersonPayment,
            self::ReimbursementCreditVoid => self::ReimbursementCredit,
            default => null,
        };
    }
}
