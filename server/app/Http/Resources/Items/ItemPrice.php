<?php

declare(strict_types=1);

namespace App\Http\Resources\Items;

use App\Enums\Memberships\PlanTerm;
use App\Http\Resources\Memberships\Money;
use App\Models\Items\ItemPrice as ItemPriceRecord;
use App\Support\PublicId;

/**
 * One term an extra item is offered on, as the API gives it (docs/design.md SVC-1, SVC-3): its length
 * and the price of one term of it. Its id is what a price is asked by, with the type `itemTerm`.
 */
final readonly class ItemPrice
{
    /**
     * @param  PublicId  $id  The term's id.
     * @param  PlanTerm  $term  Its length.
     * @param  Money  $price  The price of one term of that length, before any discount and before tax.
     * @param  bool  $offered  Whether the item may be taken on it now; a term taken off is kept, since a
     *                         holding may name it.
     */
    public function __construct(
        public PublicId $id,
        public PlanTerm $term,
        public Money $price,
        public bool $offered,
    ) {}

    /**
     * The answer for a term.
     *
     * @param  ItemPriceRecord  $term  The term, saved.
     */
    public static function of(ItemPriceRecord $term): self
    {
        return new self($term->publicId(), $term->term, Money::of($term->price()), $term->offered);
    }
}
