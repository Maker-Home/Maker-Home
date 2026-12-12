<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Contracts\Ledger\ChargesUnderWay;
use App\Enums\Payments\PaymentsChargeState;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;

/**
 * Whether a charge not yet settled pays a line (docs/design.md PAY-5, PAY-40): one ordered, being sent or
 * waiting on the payment company. The ledger's writer asks it before it voids an invoice whole, and asks
 * whether a charge was ordered for a line before it records the charge's payment of it. It reads
 * the charges alone, so the writer that asks it needs nothing else of charging.
 */
final readonly class ChargeHolds implements ChargesUnderWay
{
    /**
     * Whether a charge not yet settled pays any of the lines.
     *
     * @param  list<InvoiceLine>  $lines  The lines.
     */
    #[\Override]
    public function hasChargeForAny(array $lines): bool
    {
        if ($lines === []) {
            return false;
        }
        $open = array_map(static fn (PaymentsChargeState $state): string => $state->value, array_values(array_filter(PaymentsChargeState::cases(), static fn (PaymentsChargeState $state): bool => ! $state->isSettled())));

        return Charge::query()->whereIn('state', $open)
            ->whereIn('id', ChargeLine::query()->select('charge_id')->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines)))
            ->exists();
    }

    /**
     * Whether a charge, by its public id, is of a payer and pays a line, whatever its state.
     *
     * @param  string  $chargeId  The charge's public id.
     * @param  int  $payerKey  The payer's row key.
     * @param  InvoiceLine  $line  The line.
     */
    #[\Override]
    public function isOrderedFor(string $chargeId, int $payerKey, InvoiceLine $line): bool
    {
        return Charge::query()->where('public_id', $chargeId)->where('person_id', $payerKey)
            ->whereIn('id', ChargeLine::query()->select('charge_id')->where('invoice_line_id', $line->id))
            ->exists();
    }
}
