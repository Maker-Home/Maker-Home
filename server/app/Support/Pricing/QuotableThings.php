<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Ledger\DueItem;

/**
 * The things anyone may ask the price of (docs/design.md PAY-17, PAY-70; the plan's P2-08 block): a
 * registry by kind of line, by which the part that owns a kind turns the id of one of its things, or an
 * amount a payer chose, into the {@see DueItem} it would bill. The pricing part registers a membership
 * plan; the services part and the donations part each register their own, from their own
 * service providers' `boot()`, and no list of kinds is kept in one file.
 *
 * Each entry answers only what the public may buy, because the operation that asks is public: a thing
 * that does not exist, or that the public cannot buy, is answered null, and the asker cannot tell the
 * two apart. A kind has one entry, so a second part that would answer it is refused at boot.
 */
final class QuotableThings
{
    /** @var array<string, \Closure(QuoteAsk): ?DueItem> What turns an ask into a thing to bill, by the kind's value. */
    private array $entries = [];

    /**
     * Register what turns an ask of one kind into a thing to bill.
     *
     * @param  InvoiceLineKind  $kind  The kind it answers.
     * @param  \Closure(QuoteAsk): ?DueItem  $answer  The thing to bill an ask names, its kind the kind
     *                                                registered; null for one that does not exist or that
     *                                                the public cannot buy.
     *
     * @throws \LogicException When the kind has an entry already.
     */
    public function add(InvoiceLineKind $kind, \Closure $answer): void
    {
        if (isset($this->entries[$kind->value])) {
            throw new \LogicException("The kind of line {$kind->value} is quotable once.");
        }
        $this->entries[$kind->value] = $answer;
    }

    /**
     * The thing to bill an ask names.
     *
     * @param  InvoiceLineKind  $kind  The kind asked for.
     * @param  QuoteAsk  $ask  What names the thing.
     * @return ?DueItem Null where no part answers the kind, the thing does not exist, or the public cannot
     *                  buy it.
     *
     * @throws \LogicException When an entry answers a thing of another kind.
     */
    public function find(InvoiceLineKind $kind, QuoteAsk $ask): ?DueItem
    {
        $entry = $this->entries[$kind->value] ?? null;
        $item = $entry === null ? null : $entry($ask);
        if ($item !== null && $item->kind !== $kind) {
            throw new \LogicException("The quotable kind {$kind->value} answered a thing of the kind {$item->kind->value}.");
        }

        return $item;
    }

    /**
     * The kinds some part answers, in the order they were registered.
     *
     * @return list<InvoiceLineKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (string $kind): InvoiceLineKind => InvoiceLineKind::from($kind), array_keys($this->entries));
    }
}
