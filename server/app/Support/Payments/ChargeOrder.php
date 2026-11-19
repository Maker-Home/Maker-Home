<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Payments\Charger;
use App\Support\ActedBy;
use App\Support\Integrations\PaymentFields;

/**
 * A charge to order (docs/design.md PAY-16, PAY-33, PAY-34): whose money, the lines of the ledger it pays,
 * what ordered it, what the payer's statement may say, whether the payer is there, and the admin who
 * orders it for the payer. {@see Charger} charges each line what it owes when the order is made.
 */
final readonly class ChargeOrder
{
    /** The most characters a description has. */
    public const int DESCRIPTION_MAX_LENGTH = 200;

    /**
     * @param  Person  $payer  Whose money.
     * @param  list<InvoiceLine>  $lines  The lines it pays, in order, each on an invoice the payer pays, each once.
     * @param  PaymentsChargeOrigin  $origin  What ordered it, whose follow-up is told how it ended.
     * @param  string  $description  What it is for, as the payer's statement may show it: plain words, as
     *                               a request to a plugin takes them ({@see PaymentFields::isWords()}), so an
     *                               order that could never be sent is never made.
     * @param  bool  $payerPresent  Whether the payer is there waiting, so it is dropped unsent past its life; false for a renewal, which never is.
     * @param  ?string  $originKey  What made it, unique, so the same order made twice is one charge; null where nothing repeats it.
     * @param  ?ActedBy  $orderedBy  The admin or the integration key who orders it for the payer; null where the payer or the system does.
     *
     * @throws \InvalidArgumentException When it pays no line, a line twice, or its description is empty, too
     *                                   long, or holds a control character or a card's number.
     */
    public function __construct(
        public Person $payer,
        public array $lines,
        public PaymentsChargeOrigin $origin,
        public string $description,
        public bool $payerPresent,
        public ?string $originKey = null,
        public ?ActedBy $orderedBy = null,
    ) {
        if ($lines === []) {
            throw new \InvalidArgumentException('A charge pays at least one line.');
        }
        $keys = array_map(static fn (InvoiceLine $line): int => $line->id, $lines);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('A charge pays each line once.');
        }
        if (trim($description) === '' || mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH) {
            throw new \InvalidArgumentException('A charge says what it is for in 1 to '.self::DESCRIPTION_MAX_LENGTH.' characters.');
        }
        if (! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A charge says what it is for in plain words, with no control character and no card number.');
        }
        if ($originKey !== null && trim($originKey) === '') {
            throw new \InvalidArgumentException('A charge\'s origin key is not blank.');
        }
    }
}
