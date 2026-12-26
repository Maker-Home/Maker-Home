<?php

declare(strict_types=1);

namespace App\Contracts\Purchases;

use App\Services\Purchases\SignInGrantingPurchases;
use App\Support\Purchases\AskedAgreement;
use App\Support\Purchases\PlacedPurchase;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseRefused;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Refusal;

/**
 * What the part that sells one type of purchase answers for it (PAY-2): one class for each
 * type, added to {@see PurchaseTypes} from that part's service provider. The ground keeps what is common to
 * every purchase (its secret, its price, its signatures, its time limit, its checkout and the guard) and
 * asks the type the rest, at fixed moments.
 */
interface PurchaseType
{
    /**
     * Whether what it buys can be given now. Asked under the purchase's lock, after the type's own locks:
     * before a checkout is begun, in the transaction that orders the charge, and before a purchase with
     * nothing to pay is completed. It writes nothing.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return ?Refusal The refusal to answer, of a code in {@see PurchaseTypes::REFUSALS}; null where it can be given.
     */
    public function checkAvailable(PurchaseContext $purchase): ?Refusal;

    /**
     * Each agreement it asks, by agreement and then attendee, at most 25: asked by the read, and before it
     * is paid or completed.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     * @return list<AskedAgreement>
     */
    public function listRequiredAgreements(PurchaseContext $purchase): array;

    /**
     * Each agreement each of some purchases asks, as {@see listRequiredAgreements()} answers it for each alone:
     * what is the same for them all, such as the session they are for and what it asks, read once for them all,
     * so a page of purchases costs what a page of one does (API-5).
     *
     * @param  list<PurchaseContext>  $purchases  The purchases, each of this type.
     * @return array<int, list<AskedAgreement>> By the purchase's row key, for each given.
     */
    public function listRequiredAgreementsOfEach(array $purchases): array;

    /**
     * Take the type's own locks for the transaction, before any payer's: the session's row, for a seat.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    public function lockForPlacing(PurchaseContext $purchase): void;

    /**
     * Whether placing the purchase gives the address a visitor typed a sign-in: a visitor's joining, or a
     * visitor's item at a recurring price. Such a purchase follows {@see SignInGrantingPurchases}.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    public function grantsSignIn(PurchaseContext $purchase): bool;

    /**
     * Make what it bought, in the transaction that completes it and under a savepoint: the buyer where
     * none is on record, each other person, and its own records, announcing their hooks. It never calls a
     * plugin or the notifier. What should not stand any more is made all the same and undone by
     * {@see afterPlaced()}.
     *
     * @param  PurchaseContext  $purchase  The purchase, with what was typed.
     * @return PlacedPurchase|PurchaseRefused What it made, or that it cannot be given at all.
     */
    public function place(PurchaseContext $purchase): PlacedPurchase|PurchaseRefused;

    /**
     * Told once the payment is recorded, or at once where nothing was paid, in that transaction: it pushes
     * jobs, and cancels by its own path what should not stand any more, which gives the money back.
     *
     * @param  PurchaseContext  $purchase  The purchase, completed, with what it made.
     */
    public function afterPlaced(PurchaseContext $purchase): void;

    /**
     * The public id of the session it buys seats at, which the checkout guard counts by; null for none.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    public function getSessionId(PurchaseContext $purchase): ?string;

    /**
     * What the payer's statement may say of it: one line of plain words, naming no person, of 1 to 200
     * characters.
     *
     * @param  PurchaseContext  $purchase  The purchase.
     */
    public function description(PurchaseContext $purchase): string;
}
