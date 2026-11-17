<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Contracts\RateLimits\RefusedCredentialLimit;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Purchases\SetPurchaseDiscountCodeRequest;
use App\Http\Resources\Purchases\Purchase as PurchaseAnswer;
use App\Models\Purchases\Purchase;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchasePrices;
use App\Support\Api\AddressFacts;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;

/**
 * Keep a discount code with a purchase (docs/design.md PAY-17, R622): the purchase's own page calls it when
 * the buyer types a code and presses Apply, before the checkout page. Every line is priced again, and the
 * answer shows each line's discount by the code's words and the new total. It claims nothing: the code's use
 * is claimed when the purchase's charge is ordered, or when it is completed with nothing to pay, and a
 * checkout begun before the code changed is refused when completed. A code set again replaces the one kept.
 *
 * A wrong code is a guess at a secret. A code that is unknown, used up, ended, outside its days, another
 * person's, for one named person where the buyer is not on record, or for nothing the purchase bills is one
 * answer, `codeRefused`, in the same words, and each is counted against the caller's address as a refused
 * credential is; an address past its number of those is answered `overLimit`, with `Retry-After`, before its
 * code is looked at. A buyer not on record is priced as a new person, so a limit for each person does not
 * bind them until they are on record.
 *
 * Anyone may call it with the purchase's secret. A PUT, so sending it twice is the same as once.
 */
final readonly class SetPurchaseDiscountCode
{
    /**
     * @param  PurchasePrices  $prices  Keeps the code and prices the purchase again.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret.
     * @param  RefusedCredentialLimit  $guesses  Counts each refused code against the caller's address.
     */
    public function __construct(
        private PurchasePrices $prices,
        private PurchaseCallers $callers,
        private RefusedCredentialLimit $guesses,
    ) {}

    /**
     * Keep it.
     *
     * @param  SetPurchaseDiscountCodeRequest  $request  The secret and the code.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return PurchaseAnswer|RefusalResponse|Refusal A refusal with code `notFound` for a wrong secret;
     *                                                `purchaseExpired` for one no longer open;
     *                                                `paymentUnderWay` while a charge for it is not settled;
     *                                                `codeRefused` for a code that cannot be used;
     *                                                `currencyRefused` or `priceUnavailable` where the
     *                                                price cannot be worked out. The answer `overLimit`,
     *                                                with `Retry-After`, for an address past its number of
     *                                                refused codes.
     */
    public function __invoke(SetPurchaseDiscountCodeRequest $request, Purchase $purchaseId): PurchaseAnswer|RefusalResponse|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        $address = AddressFacts::of($request)->callerAddress();
        $overLimit = $this->guesses->overLimit($address);
        if ($overLimit !== null) {
            return $overLimit;
        }
        $set = $this->prices->setCode($purchaseId, $request->code());
        if ($set instanceof Refusal) {
            return $set->code === RefusalCode::CodeRefused ? ($this->guesses->refusedCredential($address) ?? $set) : $set;
        }

        return PurchaseAnswer::of($set);
    }
}
