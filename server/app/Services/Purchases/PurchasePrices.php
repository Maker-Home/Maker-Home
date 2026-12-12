<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Donations\DonationOffers;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Enums\Pricing\ClaimingOrderType;
use App\Enums\Purchases\PurchaseType;
use App\Models\Pricing\DiscountCode;
use App\Models\Purchases\Purchase;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountRedemptions;
use App\Support\Api\StandardRefusals;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\ClaimingOrder;
use App\Support\Purchases\PurchaseContext;
use App\Support\Purchases\PurchaseView;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A discount code and a donation on a purchase (docs/design.md PAY-17, PAY-18, R622): the buyer sets them
 * and clears them before paying, and the code's use is claimed when the purchase is paid.
 *
 * Each setter prices every line of the purchase again, by the one price quote that prices an invoice and
 * the price asked of `quotePrice`, so what the buyer is shown is what the invoice raised from the purchase's
 * lines charges, to the smallest unit. The lines are the type's own, in their order, then the donation the
 * buyer added. A code never takes anything off a donation (PAY-17), and a donation is taxed as the tax table
 * classes its type. A setter claims nothing: its price asks as the purchase, so a use the purchase holds is
 * its own and not counted against the code's limits.
 *
 * The use is claimed by {@see claim()}, in the transaction that begins a checkout of the purchase, that
 * orders its charge or that completes it with nothing to pay, under the code's lock, so of two purchases
 * that want its last use one is refused there and nothing is charged for it. A code that no longer holds is
 * left out wherever the purchase is priced ({@see Purchases::withoutDeadCode()}): a setter and paying take it
 * off, and a read prices without it. The claim names the purchase, and counts once it is completed, and
 * while it is open only as long as a checkout of it can still be paid ({@see Purchases::claimsCounting()}):
 * a checkout that expires at the payment company, or whose charge fails or is dropped, and a purchase that
 * expires, is canceled or ends unfulfilled, free its use with no sweep. A code replaced or taken off
 * releases the purchase's claim of it. A purchase claims again: a checkout begun again, or tried again
 * after a decline, claims afresh under the code's lock. A claim by a buyer not on record names no payer
 * until the purchase is completed and gives it one.
 */
final readonly class PurchasePrices
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each setter. Its default connection is asked at each call.
     * @param  Purchases  $purchases  The purchase, its checks and its lines.
     * @param  PriceQuotes  $prices  Prices the lines.
     * @param  DiscountRedemptions  $redemptions  Finds a code and claims its use.
     * @param  DonationOffers  $donations  The thing to bill for a donation.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Purchases $purchases,
        private PriceQuotes $prices,
        private DiscountRedemptions $redemptions,
        private DonationOffers $donations,
        private MembershipDays $days,
    ) {}

    /**
     * The order a purchase claims a code as.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    public static function orderOf(Purchase $purchase): ClaimingOrder
    {
        return new ClaimingOrder(ClaimingOrderType::Purchase, $purchase->public_id);
    }

    /**
     * Whether a code typed for a purchase is a guess, judged for its buyer today and the purchase's own
     * claim ({@see DiscountRedemptions::isGuess()}).
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @param  string  $typed  The code as typed, in any case.
     */
    public function isGuess(Purchase $purchase, string $typed): bool
    {
        return $this->redemptions->isGuess($typed, $this->purchases->getDetails($purchase)->buyer, $this->days->today(), self::orderOf($purchase));
    }

    /**
     * Keep a discount code with a purchase, in place of any it had, and price it again, in a transaction of
     * its own. A claim of the code it replaces is released. Setting it claims nothing.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @param  string  $typed  The code as typed, in any case.
     * @return PurchaseView|Refusal A refusal with code `purchaseExpired` for one no longer open,
     *                              `paymentUnderWay` while a charge for it is not settled, `codeRefused` for a
     *                              code that cannot be used by this buyer today or that takes nothing off
     *                              any of its lines, `currencyRefused` or `priceUnavailable` as the price
     *                              quote answers.
     */
    public function setCode(Purchase $purchase, string $typed): PurchaseView|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($purchase, $typed): PurchaseView|Refusal {
            $locked = $this->purchases->locked($purchase);
            $refused = $this->purchases->refusalToPayFirst($locked);
            if ($refused !== null) {
                return $refused;
            }
            $code = $this->redemptions->findByCode($typed);
            if ($code === null) {
                return DiscountRedemptions::refused();
            }

            $details = $this->purchases->getDetails($locked);

            return $this->priceAgain($details, $code, $details->donation?->item);
        });
    }

    /**
     * Take the discount code off a purchase and price it again, in a transaction of its own, releasing the
     * claim a checkout of it made of the code. One with no code is answered as it stands.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @return PurchaseView|Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`, or
     *                              `currencyRefused` or `priceUnavailable` as the price quote answers.
     */
    public function clearCode(Purchase $purchase): PurchaseView|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($purchase): PurchaseView|Refusal {
            $locked = $this->purchases->locked($purchase);
            $refused = $this->purchases->refusalToPayFirst($locked);
            if ($refused !== null) {
                return $refused;
            }
            if ($locked->discount_code_id === null) {
                return $this->purchases->view($locked);
            }

            $details = $this->purchases->getDetails($locked);

            return $this->priceAgain($details, null, $details->donation?->item);
        });
    }

    /**
     * Add a donation toward an item to a purchase, in place of any it had, and price it again, in a
     * transaction of its own: one more line, which gives once (PAY-18).
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @param  string  $itemPriceId  The donation item's price paid once, as it arrived.
     * @param  ?Money  $amount  The amount given, where the price has none; null where it has its own.
     * @return PurchaseView|Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`; `unavailable`
     *                              where donations are not taken; `unknownReference` for a price that is
     *                              not a donation's paid once that anyone may give; `invalidArgument` for an
     *                              amount left out, given against the price or not above nothing, or for a
     *                              purchase of an item; `currencyRefused` for an amount in another
     *                              currency; `priceUnavailable` as the price quote answers. A code kept
     *                              with the purchase that no longer holds for its buyer today is taken off.
     */
    public function setDonation(Purchase $purchase, string $itemPriceId, ?Money $amount): PurchaseView|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($purchase, $itemPriceId, $amount): PurchaseView|Refusal {
            $locked = $this->purchases->locked($purchase);
            $refused = $this->purchases->refusalToPayFirst($locked);
            if ($refused !== null) {
                return $refused;
            }
            if ($locked->type === PurchaseType::Item) {
                return StandardRefusals::invalidArgument(['itemPriceId' => 'A purchase of an item takes no added donation.'], 'A purchase of an item, a donation among them, takes no added donation: give again by starting another.');
            }
            $details = $this->purchases->getDetails($locked);
            $donation = $this->donations->getDueItem($itemPriceId, $amount, $details->buyer?->public_id);
            if ($donation instanceof Refusal) {
                return $donation;
            }

            return $this->priceAgain($details, $this->holdingCode($details), $donation);
        });
    }

    /**
     * Take the donation off a purchase and price it again, in a transaction of its own. One with no
     * donation is answered as it stands.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @return PurchaseView|Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`, or
     *                              `currencyRefused` or `priceUnavailable` as the price quote answers. A code
     *                              kept with the purchase that no longer holds for its buyer today is taken off.
     */
    public function clearDonation(Purchase $purchase): PurchaseView|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($purchase): PurchaseView|Refusal {
            $locked = $this->purchases->locked($purchase);
            $refused = $this->purchases->refusalToPayFirst($locked);
            if ($refused !== null) {
                return $refused;
            }
            $details = $this->purchases->getDetails($locked);
            if ($details->donation === null) {
                return $this->purchases->view($locked);
            }

            return $this->priceAgain($details, $this->holdingCode($details), null);
        });
    }

    /**
     * Price a purchase again where a discount on its kept lines no longer holds today, and keep that price,
     * inside the caller's transaction, which pays or completes it ({@see Purchases::withoutDeadCode()}): a
     * code that no longer holds is taken off, and a discount that applied by itself whose affiliation ended or ran
     * out comes off the lines, so the total the caller was shown is held to it after. The code's row is read
     * under the lock a claim takes, so a use another order claims at that moment is counted. A purchase
     * whose discounts all hold is left as it is.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @return ?Refusal The refusal the price quote answers, `priceUnavailable` or `currencyRefused`; null
     *                  where the purchase now keeps only discounts that hold, or none.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function dropDeadCode(Purchase $purchase): ?Refusal
    {
        $again = $this->purchases->withoutDeadCode($this->purchases->getDetails($purchase), true);
        if ($again === null || $again instanceof Refusal) {
            return $again;
        }
        $this->purchases->keepPrice($purchase, $again['lines'], $again['codeId']);
        $this->redemptions->releaseOthers(self::orderOf($purchase), $again['codeId']);

        return null;
    }

    /**
     * Claim the use of the code kept with a purchase, inside the transaction that begins a checkout of it,
     * that orders its charge, that tries a declined one again or that completes it with nothing to pay, after
     * every other check of paying it: a claim the purchase made of another code is released first. A
     * purchase with no code claims nothing, and releases any claim it made; so does one whose kept lines
     * carry no discount of its code, since a discount that applied by itself took more off (PAY-17): the
     * code is claimed only where it applied. The same purchase claiming again is answered the claim it made
     * while it counts; one that stopped counting, or was released, is judged afresh and counts again where a
     * use is left.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @return ?Refusal A refusal with code `codeRefused` where the code can no longer be used: its last use
     *                  went to another order, it ended, or its days are past. Null where the use is
     *                  claimed, or there is none to claim.
     *
     * @throws \LogicException Outside a transaction.
     */
    public function claim(Purchase $purchase): ?Refusal
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('A purchase claims its code in the transaction that orders its charge.');
        }
        $order = self::orderOf($purchase);
        $applied = Purchases::codeApplied($this->purchases->linesOf($purchase));
        $this->redemptions->releaseOthers($order, $applied ? $purchase->discount_code_id : null);
        if (! $applied) {
            return null;
        }
        $code = $this->codeOf($purchase);
        if ($code === null) {
            return $purchase->discount_code_id === null ? null : DiscountRedemptions::refused();
        }
        $claimed = $this->redemptions->claim($code->code, $this->purchases->getDetails($purchase)->buyer, $order, $this->days->today());

        return $claimed instanceof Refusal ? $claimed : null;
    }

    /**
     * Price a purchase's lines again, its type's own in their order and then a donation, with a code, and
     * keep the price.
     *
     * @param  PurchaseContext  $details  The purchase, locked.
     * @param  ?DiscountCode  $code  The code to keep with it; null for none.
     * @param  ?DueItem  $donation  The donation added; null for none.
     * @return PurchaseView|Refusal The refusal the price quote answers.
     */
    private function priceAgain(PurchaseContext $details, ?DiscountCode $code, ?DueItem $donation): PurchaseView|Refusal
    {
        $own = array_map(static fn (PricedLine $line): DueItem => $line->item, $details->lines);
        $items = $donation === null ? $own : [...$own, $donation];
        $lines = [];
        if ($items !== []) {
            $priced = $this->prices->quote(new PriceRequest($items, $this->days->today(), $details->buyer?->public_id, $code?->code, self::orderOf($details->purchase)));
            if ($priced instanceof Refusal) {
                return $priced;
            }
            $lines = $priced;
        }
        $this->purchases->keepPrice($details->purchase, $lines, $code?->id);
        // A code replaced or taken off frees the use a checkout of the purchase claimed of it, once.
        $this->redemptions->releaseOthers(self::orderOf($details->purchase), $code?->id);

        return $this->purchases->view($details->purchase);
    }

    /**
     * The code kept with a purchase where it still holds for its buyer today, read under the lock a claim
     * takes; null for none, or for one that no longer holds, which a setter takes off.
     *
     * @param  PurchaseContext  $details  The purchase, locked.
     */
    private function holdingCode(PurchaseContext $details): ?DiscountCode
    {
        $purchase = $details->purchase;
        $holders = $this->redemptions->holderKeys(array_map(static fn (PricedLine $line): ?string => $line->item->personId ?? $details->buyer?->public_id, $details->lines));
        if ($purchase->discount_code_id === null || ! $this->redemptions->stillHolds($purchase->discount_code_id, $details->buyer, $this->days->today(), self::orderOf($purchase), true, array_values(array_filter($holders, static fn (?int $key): bool => $key !== null)))) {
            return null;
        }

        return $this->codeOf($purchase);
    }

    /**
     * The code kept with a purchase; null for none, or for one that is no longer on record.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    private function codeOf(Purchase $purchase): ?DiscountCode
    {
        return $purchase->discount_code_id === null ? null : $this->redemptions->byKey($purchase->discount_code_id);
    }
}
