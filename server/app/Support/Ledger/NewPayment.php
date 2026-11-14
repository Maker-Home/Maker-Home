<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Support\Memberships\Money;

/**
 * A payment to record (docs/design.md PAY-5, PAY-12, PAY-16): who paid, how much, how, the system's own
 * reference for it, the day it was received, and the lines it pays, in the order they are paid. What it
 * pays beyond what those lines owe is kept as a credit to the payer.
 */
final readonly class NewPayment
{
    /**
     * @param  Person  $payer  Who paid.
     * @param  Money  $amount  How much, above nothing.
     * @param  LedgerPaymentMethod  $method  How.
     * @param  string  $reference  The system's own reference for it, unique: a payment recorded again with
     *                             the same reference is the first one, and moves no money a second time.
     *                             A provider's charge gives its own id; a payment made outside gives a
     *                             random one.
     * @param  string  $receivedOn  The day it was received, `Y-m-d` in the organization's time zone.
     * @param  list<InvoiceLine>  $lines  The lines it pays, in order; each the payer's, and each once.
     * @param  ?string  $providerId  The public id of the provider it came through; null for one made outside.
     * @param  ?string  $note  A note, as an admin wrote it.
     * @param  ?Person  $recordedBy  The admin who records it by hand; null for the system.
     *
     * @throws \InvalidArgumentException When the amount is not above nothing, the reference is empty, the
     *                                   day is not `Y-m-d`, or a line is named twice.
     */
    public function __construct(
        public Person $payer,
        public Money $amount,
        public LedgerPaymentMethod $method,
        public string $reference,
        public string $receivedOn,
        public array $lines,
        public ?string $providerId = null,
        public ?string $note = null,
        public ?Person $recordedBy = null,
    ) {
        if ($amount->amount <= 0) {
            throw new \InvalidArgumentException('A payment is above nothing.');
        }
        if (trim($reference) === '') {
            throw new \InvalidArgumentException('A payment has a reference.');
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $receivedOn);
        if ($parsed === false || $parsed->format('Y-m-d') !== $receivedOn) {
            throw new \InvalidArgumentException("A payment's day is Y-m-d: {$receivedOn}.");
        }
        $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('A payment names each line once.');
        }
    }
}
