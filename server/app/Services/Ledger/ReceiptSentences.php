<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Ledger\ReceiptSentence;
use App\Enums\Ledger\InvoiceLineType;
use Closure;

/**
 * What the receipt of a payment says about each type of line it paid (docs/design.md PAY-13, SVC-8): one
 * {@see ReceiptSentence} for a type at most, registered by the part that owns what lines of that type are
 * for, from its service provider's `boot()`. A type nobody registers adds nothing to the receipt. One per
 * process, bound as a singleton by the ledger part.
 */
final class ReceiptSentences
{
    /** @var array<string, Closure(): ReceiptSentence> The factories, by type. */
    private array $factories = [];

    /** @var array<string, ReceiptSentence> The sources made, by type. */
    private array $made = [];

    /**
     * Register what the receipt says about one type of line.
     *
     * @param  InvoiceLineType  $type  The type.
     * @param  Closure(): ReceiptSentence  $factory  Makes it when it is first needed.
     *
     * @throws \LogicException When the type has one already.
     */
    public function register(InvoiceLineType $type, Closure $factory): void
    {
        if (isset($this->factories[$type->value])) {
            throw new \LogicException("A line of type {$type->value} has its receipt's sentence already: one part owns what a type is for.");
        }
        $this->factories[$type->value] = $factory;
    }

    /**
     * What says the sentence of a type; null where the receipt says nothing of it.
     *
     * @param  InvoiceLineType  $type  The type.
     */
    public function of(InvoiceLineType $type): ?ReceiptSentence
    {
        if (! isset($this->factories[$type->value])) {
            return null;
        }

        return $this->made[$type->value] ??= ($this->factories[$type->value])();
    }
}
