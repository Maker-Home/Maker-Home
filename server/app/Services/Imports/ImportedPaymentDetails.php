<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Payment;

/**
 * The one reader and writer of what an import source gave of a payment beyond what the ledger keeps
 * (docs/design.md MIG-2, MIG-12, PAY-1): the payment company's own id for it and the card's last four
 * digits. Matching a card on file to a payment company's records (MIG-12) reads them here.
 */
final readonly class ImportedPaymentDetails
{
    /**
     * What the source gave of a payment; null for a payment no import brought, or one the source gave
     * neither fact of.
     *
     * @param  Payment  $payment  The payment.
     */
    public function of(Payment $payment): ?ImportedPaymentDetail
    {
        return ImportedPaymentDetail::query()->where('payment_id', $payment->id)->first();
    }

    /**
     * Keep what the source gives of a payment the import brought, and say whether anything was written.
     * A fact the source no longer gives is kept as it was: a later run only adds or corrects one.
     *
     * @param  Payment  $payment  The payment, brought by the import.
     * @param  ?string  $companyReference  The payment company's own id for it; null where the source has none.
     * @param  ?string  $cardLastDigits  The card's last four digits; null where the source has none.
     *
     * @throws \LogicException When the payment is not one an import brought.
     */
    public function keep(Payment $payment, ?string $companyReference, ?string $cardLastDigits): bool
    {
        if (! $payment->brought_by_import) {
            throw new \LogicException('Only a payment an import brought has details from its source.');
        }
        $row = $this->of($payment);
        if ($row === null) {
            if ($companyReference === null && $cardLastDigits === null) {
                return false;
            }
            $row = new ImportedPaymentDetail;
            $row->fill(['payment_id' => $payment->id, 'company_reference' => $companyReference, 'card_last_digits' => $cardLastDigits]);
            $row->save();

            return true;
        }
        $row->fill([
            'company_reference' => $companyReference ?? $row->company_reference,
            'card_last_digits' => $cardLastDigits ?? $row->card_last_digits,
        ]);
        if (! $row->isDirty()) {
            return false;
        }
        $row->save();

        return true;
    }
}
