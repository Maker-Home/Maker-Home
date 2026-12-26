<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Payments\PaymentPluginUse;
use App\Http\Resources\Memberships\Money;
use App\Models\Items\ItemPrice as ItemPriceRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;

/**
 * One price an item is offered at, as the API gives it (SVC-1, SVC-3, PAY-18): how
 * it is paid and its amount, in the organization's currency, or none where the giver chooses it. Its id is
 * what a take names. A price offered, read in the Store's list or in an item's read, also says what the
 * checkout of a purchase at it will ask, for the caller of that read (PAY-4).
 */
#[Example(['id' => 'Bs5kD8tL', 'term' => 'monthly', 'offered' => true, 'checkoutUse' => 'recurringCharges', 'savesMethod' => false])]
final readonly class ItemPrice
{
    /**
     * @param  PublicId  $id  The price's id.
     * @param  ItemPriceTerm  $term  How it is paid: once, monthly or yearly.
     * @param  ?Money  $price  The amount of one term, before any discount and before tax; null where the
     *                         giver chooses the amount, which only a donation's price may.
     * @param  bool  $offered  Whether the item may be taken at it now; a price taken off is kept, since a
     *                         recurring item may name it.
     * @param  ?PaymentPluginUse  $checkoutUse  What the checkout of a purchase at this price is for, the use
     *                                          listPaymentPlugins is asked with: recurringCharges where it
     *                                          saves the card entered, and singlePayments otherwise; the
     *                                          purchase started at it answers the same. Given only on a
     *                                          price offered of an item bought at a checkout (offered, taken
     *                                          by anyone, with no numbered units), in the answers of
     *                                          listItems and readItem, for the caller of that call.
     * @param  ?bool  $savesMethod  Whether that purchase saves the card entered, so only a plugin that saves
     *                              one is offered: a recurring price saves it, unless the caller signed in
     *                              has a saved method, which they keep. Given where checkoutUse is.
     */
    public function __construct(
        public PublicId $id,
        public ItemPriceTerm $term,
        public ?Money $price,
        public bool $offered,
        #[MayBeLeftOut] #[Derived] public ?PaymentPluginUse $checkoutUse = null,
        #[MayBeLeftOut] #[Derived] public ?bool $savesMethod = null,
    ) {}

    /**
     * The answer for a price.
     *
     * @param  ItemPriceRecord  $term  The price, saved.
     * @param  ?bool  $savesMethod  Whether a purchase at it by the caller saves the card entered; null where
     *                              the answer says nothing of its checkout.
     */
    public static function of(ItemPriceRecord $term, ?bool $savesMethod = null): self
    {
        $price = $term->price();

        return new self(
            $term->publicId(),
            $term->term,
            $price === null ? null : Money::of($price),
            $term->offered,
            $savesMethod === null ? null : PaymentPluginUse::forCheckout(false, $savesMethod, []),
            $savesMethod,
        );
    }
}
