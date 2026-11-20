<?php

declare(strict_types=1);

namespace App\Support\Payments;

use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Payments\Charger;
use App\Support\ActedBy;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PaymentFields;

/**
 * A charge to order with what a payer's entry gave at a checkout (docs/design.md PAY-2, PAY-16, PAY-24):
 * whose money, the plugin the checkout was begun at, the id the checkout was begun under, which the charge
 * takes, the lines it pays with the part of each fixed when the checkout was begun, what ordered it and
 * the admin who orders it for the payer. The payer is always there. {@see Charger} keeps every guard of an
 * order of a saved method for it; the entry itself is the checkout's, and never on the order.
 */
final readonly class EntryChargeOrder
{
    /**
     * @param  Person  $payer  Whose money.
     * @param  InstalledPlugin  $plugin  The plugin the checkout was begun at.
     * @param  string  $reference  The id the checkout was begun under: the charge's public id.
     * @param  list<array{0: InvoiceLine, 1: int}>  $parts  Each line it pays, in order, with the part of it in minor units.
     * @param  PaymentsChargeOrigin  $origin  What ordered it, whose follow-up is told how it ended.
     * @param  string  $description  What it is for, as the payer's statement may show it.
     * @param  string  $originKey  What made it, unique, so the same completion made twice is one charge.
     * @param  ?ActedBy  $orderedBy  The admin, or the integration key, that orders it for the payer; null where the payer does.
     *
     * @throws \InvalidArgumentException When it pays no line, a line twice or a part of nothing, or a value is not of its shape.
     */
    public function __construct(
        public Person $payer,
        public InstalledPlugin $plugin,
        public string $reference,
        public array $parts,
        public PaymentsChargeOrigin $origin,
        public string $description,
        public string $originKey,
        public ?ActedBy $orderedBy = null,
    ) {
        if ($parts === []) {
            throw new \InvalidArgumentException('A charge pays at least one line.');
        }
        $keys = array_map(static fn (array $part): int => $part[0]->id, $parts);
        if (count(array_unique($keys)) !== count($keys)) {
            throw new \InvalidArgumentException('A charge pays each line once.');
        }
        foreach ($parts as [, $amount]) {
            if ($amount <= 0) {
                throw new \InvalidArgumentException('A charge pays each of its lines something.');
            }
        }
        if (! PaymentFields::isReference($reference) || trim($originKey) === '') {
            throw new \InvalidArgumentException('A charge with a payer\'s entry is named by the checkout\'s reference and an origin key.');
        }
        if (trim($description) === '' || mb_strlen($description) > ChargeOrder::DESCRIPTION_MAX_LENGTH || ! PaymentFields::isWords($description)) {
            throw new \InvalidArgumentException('A charge says what it is for in plain words of 1 to '.ChargeOrder::DESCRIPTION_MAX_LENGTH.' characters.');
        }
    }
}
