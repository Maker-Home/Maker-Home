<?php

declare(strict_types=1);

namespace App\Enums\Payments;

/**
 * Why a charge was dropped without anything being taken (docs/design.md PAY-16, PAY-9, MIG-14): read again
 * by the worker in the transaction that would have sent it, or found never to have reached its payment
 * company. It is kept as the charge's detail, so its origin's follow-up can tell an order to make again
 * on the method saved now from one to make no more.
 */
enum PaymentsDropReason: string
{
    /** An order made with the payer there was not carried out within its life, so nobody is charged long after they left. */
    case PastLife = 'pastLife';

    /** The method it was ordered on was removed, replaced, handed over or merged away before it was sent. */
    case MethodEnded = 'methodEnded';

    /** A line it pays owes less than the charge's part of it, paid another way since it was ordered. */
    case OwesLess = 'owesLess';

    /** A line it pays is now billed by another system, which charges it there. */
    case BilledElsewhere = 'billedElsewhere';

    /** The purchase it pays was completed or canceled before it was sent, so it pays nothing now. */
    case PurchaseClosed = 'purchaseClosed';

    /** What a line it pays is for ended before it was sent: a membership lapsed or a service expired, so the term is not paid (PAY-29). */
    case TermEnded = 'termEnded';

    /** It was not yet sent when its payer paid the same lines themselves, so it gave way to that payment. */
    case Replaced = 'replaced';

    /** An invoice it pays passed to another payer before it was sent, as a household's invoice does when the household's payer changes, so the former payer's method is not charged for it (MEM-2). */
    case PayerChanged = 'payerChanged';
}
