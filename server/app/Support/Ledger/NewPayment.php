<?php

declare(strict_types=1);

namespace App\Support\Ledger;

use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Support\ActedBy;
use App\Support\Memberships\Money;

/**
 * A payment to record (docs/design.md PAY-5, PAY-12, PAY-16): who paid, how much, how, the system's own
 * reference for it, the day it was received, the lines it pays, in the order they are paid, and whether
 * its payer is sent a receipt. What it pays beyond what those lines owe is kept as a credit to the payer:
 * one to spend, or, for a charge a plugin took (PAY-24), one awaiting a decision.
 */
final readonly class NewPayment
{
    /**
     * @param  Person  $payer  Who paid.
     * @param  Money  $amount  How much, above nothing.
     * @param  LedgerPaymentMethod  $method  How.
     * @param  string  $reference  The system's own reference for it, unique: a payment recorded again with
     *                             the same reference is the first one, and moves no money a second time.
     *                             A plugin's charge gives its own id; a payment made outside gives a
     *                             random one.
     * @param  string  $receivedOn  The day it was received, `Y-m-d` in the organization's time zone.
     * @param  list<InvoiceLine>  $lines  The lines it pays, in order; each the payer's, and each once.
     * @param  ?string  $pluginId  The public id of the plugin it came through; null for one made outside.
     * @param  ?string  $note  A note, as an admin wrote it.
     * @param  ?Person  $recordedBy  The admin who records it by hand; null for the system.
     * @param  array<int, int>  $upTo  The most it pays of some of its lines, by the line's row key, in minor
     *                                 units: what a source allocated to each line of an invoice, where an
     *                                 import brings a payment split over several. A line not named is paid
     *                                 up to what it owes.
     * @param  bool  $receipt  Whether its payer is sent the receipt of a payment received; false where the
     *                         payment company sends its own and the setting says none is sent here. It is
     *                         announced either way.
     * @param  ?IntegrationKey  $recordedByKey  The integration key that records it by hand, where a key calls alone with no
     *                                          person beside it; null otherwise.
     * @param  bool  $restAwaitsDecision  Whether what it pays beyond what its lines take is kept as a credit
     *                                    awaiting a decision, in place of one to spend (PAY-24): true for a
     *                                    charge a plugin took, whose lines are each paid up to their part of
     *                                    it, and where it pays nothing of any line no receipt is sent; false
     *                                    for every payment recorded by hand and every import.
     * @param  bool  $handlerFaultThrows  Whether a handler of a paid line that throws is thrown on as
     *                                    {@see PaidLineHandlerFailed}, so the caller's whole transaction is
     *                                    rolled back, in place of the payment being kept whole as a credit
     *                                    awaiting a decision: true for the charge of a purchase placed in the
     *                                    same transaction, which is then tried again as a placing that failed
     *                                    and is never both given and refunded (PAY-24); false otherwise.
     *
     * @throws \InvalidArgumentException When both a person and a key are named as who records it, or when the amount is not above nothing, the reference is empty, the
     *                                   day is not `Y-m-d`, a line is named twice, or the most it pays of
     *                                   a line is below nothing or of a line it does not name.
     */
    public function __construct(
        public Person $payer,
        public Money $amount,
        public LedgerPaymentMethod $method,
        public string $reference,
        public string $receivedOn,
        public array $lines,
        public ?string $pluginId = null,
        public ?string $note = null,
        public ?Person $recordedBy = null,
        public array $upTo = [],
        public bool $receipt = true,
        public ?IntegrationKey $recordedByKey = null,
        public bool $restAwaitsDecision = false,
        public bool $handlerFaultThrows = false,
    ) {
        if ($recordedBy !== null && $recordedByKey !== null) {
            throw new \InvalidArgumentException('A person or an integration key records it by hand, not both.');
        }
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
        foreach ($upTo as $lineKey => $most) {
            if (! in_array($lineKey, $keys, true) || $most < 0) {
                throw new \InvalidArgumentException('A payment pays at most nothing or more of a line it names.');
            }
        }
    }

    /**
     * Who records it by hand: the admin, the integration key, or the system.
     */
    public function recorder(): ActedBy
    {
        return $this->recordedByKey === null ? ActedBy::personOrSystem($this->recordedBy) : ActedBy::key($this->recordedByKey);
    }
}
