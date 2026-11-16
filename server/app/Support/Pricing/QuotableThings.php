<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;

/**
 * The things anyone may ask the price of (docs/design.md PAY-17, PAY-70; the plan's P2-08 block): a
 * registry by type of line, by which the part that owns a type turns the id of one of its things, or an
 * amount a payer chose, into the {@see DueItem} it would bill. The pricing part registers a membership
 * plan; the services part and the donations part each register their own, from their own
 * service providers' `boot()`, and no list of types is kept in one file.
 *
 * Each entry answers only what the public may buy, because the operation that asks is public: a thing
 * that does not exist, or that the public cannot buy, is answered null, and the asker cannot tell the
 * two apart. A type has one entry, so a second part that would answer it is refused at boot.
 */
final class QuotableThings
{
    /** @var array<string, \Closure(QuoteAsk): ?DueItem> What turns an ask into a thing to bill, by the type's value. */
    private array $entries = [];

    /**
     * Register what turns an ask of one type into a thing to bill.
     *
     * @param  InvoiceLineType  $type  The type it answers.
     * @param  \Closure(QuoteAsk): ?DueItem  $answer  The thing to bill an ask names, its type the type
     *                                                registered; null for one that does not exist or that
     *                                                the public cannot buy.
     *
     * @throws \LogicException When the type has an entry already.
     */
    public function add(InvoiceLineType $type, \Closure $answer): void
    {
        if (isset($this->entries[$type->value])) {
            throw new \LogicException("The type of line {$type->value} is quotable once.");
        }
        $this->entries[$type->value] = $answer;
    }

    /**
     * The thing to bill an ask names.
     *
     * @param  InvoiceLineType  $type  The type asked for.
     * @param  QuoteAsk  $ask  What names the thing.
     * @return ?DueItem Null where no part answers the type, the thing does not exist, or the public cannot
     *                  buy it.
     *
     * @throws \LogicException When an entry answers a thing of another type.
     */
    public function find(InvoiceLineType $type, QuoteAsk $ask): ?DueItem
    {
        $entry = $this->entries[$type->value] ?? null;
        $item = $entry === null ? null : $entry($ask);
        if ($item !== null && $item->type !== $type) {
            throw new \LogicException("The quotable type {$type->value} answered a thing of the type {$item->type->value}.");
        }

        return $item;
    }

    /**
     * The types some part answers, in the order they were registered.
     *
     * @return list<InvoiceLineType>
     */
    public function types(): array
    {
        return array_map(static fn (string $type): InvoiceLineType => InvoiceLineType::from($type), array_keys($this->entries));
    }
}
