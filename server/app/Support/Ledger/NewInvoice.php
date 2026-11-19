<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerInvoiceType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Support\ActedBy;

/**
 * An invoice to raise (docs/design.md PAY-5, PAY-19, INT-10): who pays, where it comes from, its priced
 * lines in the order they are shown, the day it is due, why and who raised it by hand, what it is raised
 * for, whether its charge is ordered with it, and, for an invoice an import brings, the moment it was
 * raised at its source. Only lines the price quote priced
 * are ever invoiced (D103).
 */
final readonly class NewInvoice
{
    /**
     * @param  Person  $payer  Who pays it.
     * @param  LedgerInvoiceType  $type  Where it comes from.
     * @param  list<PricedLine>  $lines  Its lines, as the price quote priced them; at least one.
     * @param  string  $dueOn  The day it is due, `Y-m-d` in the organization's time zone.
     * @param  ?string  $reason  Why, as an admin wrote it; null for one the system raises.
     * @param  ?Person  $raisedBy  The admin who raises it by hand; null for the system.
     * @param  ?string  $originKey  What it is raised for, unique: a second raise with the same key answers
     *                              the first invoice and writes nothing, so the same call made twice
     *                              raises one invoice (PAY-16). Null where the caller keeps no key; an
     *                              import always gives its own reference.
     * @param  bool  $chargeOrdered  Whether its charge is ordered in the transaction that raises it, so the
     *                               payer is not told to pay what is being charged (R182).
     * @param  ?\DateTimeImmutable  $raisedAt  The moment it was raised at the source an import brings it
     *                                         from; null for one raised here, which is raised now. Only the
     *                                         import's writer takes one.
     * @param  ?IntegrationKey  $raisedByKey  The integration key that raises it by hand, where a key calls alone with no
     *                                        person beside it; null otherwise.
     *
     * @throws \InvalidArgumentException When both a person and a key are named as who raises it, or when it has no line, or the due day is not `Y-m-d`.
     */
    public function __construct(
        public Person $payer,
        public LedgerInvoiceType $type,
        public array $lines,
        public string $dueOn,
        public ?string $reason = null,
        public ?Person $raisedBy = null,
        public ?string $originKey = null,
        public bool $chargeOrdered = false,
        public ?\DateTimeImmutable $raisedAt = null,
        public ?IntegrationKey $raisedByKey = null,
    ) {
        if ($raisedBy !== null && $raisedByKey !== null) {
            throw new \InvalidArgumentException('A person or an integration key raises it by hand, not both.');
        }
        if ($lines === []) {
            throw new \InvalidArgumentException('An invoice has at least one line.');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn);
        if ($parsed === false || $parsed->format('Y-m-d') !== $dueOn) {
            throw new \InvalidArgumentException("An invoice's due day is Y-m-d: {$dueOn}.");
        }
    }

    /**
     * Who raises it by hand: the admin, the integration key, or the system.
     */
    public function raiser(): ActedBy
    {
        return $this->raisedByKey === null ? ActedBy::personOrSystem($this->raisedBy) : ActedBy::key($this->raisedByKey);
    }
}
