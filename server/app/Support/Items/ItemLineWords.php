<?php

declare(strict_types=1);

namespace App\Support\Items;

use App\Enums\Items\ItemPriceTerm;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\Item;

/**
 * What a line of an item says and which type of line it is (docs/design.md D307, PAY-18, SVC-3): the
 * item's name, by the month or by the year where it recurs, and its unit; every line of a donation, once
 * or recurring, is of the type `donation`, a recurring term of any other item is `itemTerm`, and a price
 * paid once of an item that is no donation is a `fee`. Every line of an item that is no donation is in
 * the item's own tax class, or, where it names none, in the class of `itemTerm`; a donation's lines are in
 * the class of donations (PAY-67). Pure.
 */
final class ItemLineWords
{
    /**
     * The words of a line.
     *
     * @param  Item  $item  The item.
     * @param  ItemPriceTerm  $term  How it is paid.
     * @param  ?string  $unitNumber  The number of its unit; null for none.
     */
    public static function of(Item $item, ItemPriceTerm $term, ?string $unitNumber): string
    {
        $words = mb_substr($item->name, 0, 150).match ($term) {
            ItemPriceTerm::Once => '',
            ItemPriceTerm::Monthly => ', by the month',
            ItemPriceTerm::Yearly => ', by the year',
        };

        return $unitNumber === null ? $words : $words.', unit '.mb_substr($unitNumber, 0, 30);
    }

    /**
     * The type of a line of an item at a price.
     *
     * @param  Item  $item  The item.
     * @param  ItemPriceTerm  $term  How it is paid.
     */
    public static function typeOf(Item $item, ItemPriceTerm $term): InvoiceLineType
    {
        return match (true) {
            $item->donation => InvoiceLineType::Donation,
            $term === ItemPriceTerm::Once => InvoiceLineType::Fee,
            default => InvoiceLineType::ItemTerm,
        };
    }

    /**
     * The tax class a line of an item names as its own: the item's, for an item that is no donation; null
     * for a donation, or for an item that names no class.
     *
     * @param  Item  $item  The item.
     */
    public static function taxClassKeyOf(Item $item): ?string
    {
        return $item->donation ? null : $item->tax_class_key;
    }

    /**
     * The type whose tax class a line of an item is in where it names no class of its own: `itemTerm`,
     * for any line of an item that is no donation, paid once or recurring; null for a donation's, which is
     * in its own type's class.
     *
     * @param  Item  $item  The item.
     */
    public static function classOfTypeOf(Item $item): ?InvoiceLineType
    {
        return $item->donation ? null : InvoiceLineType::ItemTerm;
    }
}
