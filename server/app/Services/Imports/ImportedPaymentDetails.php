<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Payment;

/**
 * The one reader and writer of what an import source gave of a payment beyond what the ledger keeps
 * (docs/design.md MIG-2, MIG-3, MIG-12, PAY-1): the payment company's own id for it, the card's last four
 * digits, and what the source had allocated it to when it was brought. Matching a card on file to a
 * payment company's records (MIG-12) reads them here. What it was allocated to is written once, with the
 * payment, and never changed: a later run sets beside it what the source says now.
 */
final readonly class ImportedPaymentDetails
{
    /**
     * What the source gave of a payment; null for a payment no import brought, or one the source gave
     * none of.
     *
     * @param  Payment  $payment  The payment.
     */
    public function of(Payment $payment): ?ImportedPaymentDetail
    {
        return ImportedPaymentDetail::query()->where('payment_id', $payment->id)->first();
    }

    /**
     * The reference of another payment brought from a source that carries a payment company's id; null
     * where none does.
     *
     * @param  string  $referencePrefix  The front every reference of a payment brought from the source has.
     * @param  string  $providerReference  The payment company's id.
     * @param  string  $except  The reference of the payment asked about, which is not counted.
     */
    public function findOtherWithProviderReference(string $referencePrefix, string $providerReference, string $except): ?string
    {
        $reference = Payment::query()
            ->whereIn('id', ImportedPaymentDetail::query()->where('provider_reference', $providerReference)->select('payment_id'))
            ->where('reference', 'like', addcslashes($referencePrefix, '\\%_').'%')
            ->where('reference', '!=', $except)
            ->orderBy('id')
            ->value('reference');

        return is_string($reference) ? $reference : null;
    }

    /**
     * Keep what the source gives of a payment the import brought, and say whether anything was written.
     * A fact the source no longer gives is kept as it was: a later run only adds or corrects one. What it
     * was allocated to is written with the row, when the payment is brought, and never replaced.
     *
     * @param  Payment  $payment  The payment, brought by the import.
     * @param  ?string  $providerReference  The payment company's own id for it; null where the source has none.
     * @param  ?string  $cardLastDigits  The card's last four digits; null where the source has none.
     * @param  ?list<array{0: string, 1: ?int}>  $allocations  The source's ids of the invoices it pays, each
     *                                                         with its amount where given, as it is
     *                                                         brought; null for a later run.
     *
     * @throws \LogicException When the payment is not one an import brought.
     */
    public function keep(Payment $payment, ?string $providerReference, ?string $cardLastDigits, ?array $allocations = null): bool
    {
        if (! $payment->brought_by_import) {
            throw new \LogicException('Only a payment an import brought has details from its source.');
        }
        $row = $this->of($payment);
        if ($row === null) {
            if ($providerReference === null && $cardLastDigits === null && $allocations === null) {
                return false;
            }
            $row = new ImportedPaymentDetail;
            $row->fill(['payment_id' => $payment->id, 'provider_reference' => $providerReference, 'card_last_digits' => $cardLastDigits, 'source_allocations' => $allocations]);
            $row->save();

            return true;
        }
        $row->fill([
            'provider_reference' => $providerReference ?? $row->provider_reference,
            'card_last_digits' => $cardLastDigits ?? $row->card_last_digits,
        ]);
        if (! $row->isDirty()) {
            return false;
        }
        $row->save();

        return true;
    }
}
