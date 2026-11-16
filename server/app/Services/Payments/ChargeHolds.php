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
 * waiting on the payment company. The ledger's writer asks it before it voids an invoice whole. It reads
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
    public function paysAnyOf(array $lines): bool
    {
        if ($lines === []) {
            return false;
        }
        $open = array_map(static fn (PaymentsChargeState $state): string => $state->value, array_values(array_filter(PaymentsChargeState::cases(), static fn (PaymentsChargeState $state): bool => ! $state->isSettled())));

        return Charge::query()->whereIn('state', $open)
            ->whereIn('id', ChargeLine::query()->select('charge_id')->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines)))
            ->exists();
    }
}
