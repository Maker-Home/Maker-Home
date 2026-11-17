<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Http\Resources\Memberships\Money;
use App\Models\Items\ItemPrice as ItemPriceRecord;
use App\Support\PublicId;

/**
 * One price an item is offered at, as the API gives it (docs/design.md D307, SVC-1, SVC-3, PAY-18): how
 * it is paid and its amount, in the organization's currency, or none where the giver chooses it. Its id is
 * what a take names.
 */
final readonly class ItemPrice
{
    /**
     * @param  PublicId  $id  The price's id.
     * @param  ItemPriceTerm  $term  How it is paid: once, monthly or yearly.
     * @param  ?Money  $price  The amount of one term, before any discount and before tax; null where the
     *                         giver chooses the amount, which only a donation's price may.
     * @param  bool  $offered  Whether the item may be taken at it now; a price taken off is kept, since a
     *                         recurring item may name it.
     */
    public function __construct(
        public PublicId $id,
        public ItemPriceTerm $term,
        public ?Money $price,
        public bool $offered,
    ) {}

    /**
     * The answer for a price.
     *
     * @param  ItemPriceRecord  $term  The price, saved.
     */
    public static function of(ItemPriceRecord $term): self
    {
        $price = $term->price();

        return new self($term->publicId(), $term->term, $price === null ? null : Money::of($price), $term->offered);
    }
}
