<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Billing\DueItemSource;
use App\Enums\Ledger\InvoiceLineKind;

/**
 * The parts that bill something (docs/design.md PAY-33): each registers its {@see DueItemSource} here once,
 * from its own service provider's `boot()`, with the kinds of line it answers, and the billing schedule
 * asks every one. No list of sources is kept in one file, and a source of a later round adds itself
 * without editing this.
 *
 * A part registers a closure that makes its source, so nothing it depends on is built at boot in every
 * process: the source is made the first time the schedule asks, and once. A kind of line has one source,
 * so two parts that would each bill one kind are refused at boot, not found out on an invoice.
 */
final class DueItemSources
{
    /** @var array<string, \Closure(): DueItemSource> What makes each source, by the source's name. */
    private array $makers = [];

    /** @var array<string, DueItemSource> Each source made so far, by its name. */
    private array $made = [];

    /** @var array<string, string> The name of the source of each kind of line, by the kind's value. */
    private array $sourceOfKind = [];

    /**
     * Register a source.
     *
     * @param  string  $name  The source's name, for the message that refuses a second one: its part's.
     * @param  list<InvoiceLineKind>  $kinds  The kinds of line it answers, at least one.
     * @param  \Closure(): DueItemSource  $make  What makes the source, called the first time it is asked.
     *
     * @throws \LogicException When the name is taken, no kind is named, or a kind has a source already.
     */
    public function add(string $name, array $kinds, \Closure $make): void
    {
        if (isset($this->makers[$name])) {
            throw new \LogicException("The source of things to bill {$name} is registered twice.");
        }
        if ($kinds === []) {
            throw new \LogicException("The source of things to bill {$name} names no kind of line it answers.");
        }
        foreach ($kinds as $kind) {
            if (isset($this->sourceOfKind[$kind->value])) {
                throw new \LogicException("The kind of line {$kind->value} is answered by {$this->sourceOfKind[$kind->value]} already, so {$name} cannot answer it too.");
            }
        }
        foreach ($kinds as $kind) {
            $this->sourceOfKind[$kind->value] = $name;
        }
        $this->makers[$name] = $make;
    }

    /**
     * Every registered source, in the order they were registered, each made once.
     *
     * @return list<DueItemSource>
     */
    public function all(): array
    {
        $sources = [];
        foreach ($this->makers as $name => $make) {
            $sources[] = $this->made[$name] ??= $make();
        }

        return $sources;
    }

    /**
     * The kinds of line some registered source answers, in the order they were registered.
     *
     * @return list<InvoiceLineKind>
     */
    public function kinds(): array
    {
        return array_map(static fn (string $kind): InvoiceLineKind => InvoiceLineKind::from($kind), array_keys($this->sourceOfKind));
    }
}
