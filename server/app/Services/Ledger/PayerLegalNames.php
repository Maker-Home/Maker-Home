<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\People\Person;

/**
 * The payer's legal name an invoice or a payment keeps (docs/design.md MEM-13, PAY-5, P7). An invoice and
 * a payment are each a document of the moment they were written. The ledger writes the legal name of the
 * person the row is written for into the row, in the statement that writes it, and nothing changes it
 * afterwards: not a change of the legal name, not an ID check that locks it, not a merge that moves the
 * row to the person kept. Every answer and report that gives the name reads it from the row, never from
 * the person, but for a row written without it, before the name was kept or by older code while an update
 * finishes, which has none and is read with that person's legal name as it is now.
 *
 * A kept name is that person's field: it is shown only to a caller who may see that person's profile,
 * which is not always the profile of whoever pays the invoice now ({@see self::keptFor()}).
 *
 * While the migration that adds the columns is pending ({@see PayerLegalNameColumns}), a row is written
 * without the name.
 */
final readonly class PayerLegalNames
{
    /**
     * @param  PayerLegalNameColumns  $columns  Whether the rows keep the name yet.
     */
    public function __construct(private PayerLegalNameColumns $columns) {}

    /**
     * The column to write with a new invoice or payment: the legal name of the person it is written for
     * as it stands at this moment, read inside the write; no column while the migration is pending, or for
     * a person not on file, whom the insert's own check refuses.
     *
     * @param  int  $payerKey  The row key of the person the row is written for.
     * @return array<string, string>
     */
    public function toWrite(int $payerKey): array
    {
        if (! $this->columns->areThere()) {
            return [];
        }
        $name = Person::query()->whereKey($payerKey)->value('legal_name');

        return is_string($name) ? ['payer_legal_name' => $name] : [];
    }

    /**
     * The legal name an invoice or a payment keeps of the person it was written for; for a row written
     * before the name was kept, that person's legal name as it is now.
     *
     * @param  Invoice|Payment  $row  The invoice or the payment.
     * @param  Person  $writtenFor  The person it was written for: who it was raised for, or who paid.
     */
    public function of(Invoice|Payment $row, Person $writtenFor): string
    {
        return $row->payer_legal_name ?? $writtenFor->legal_name;
    }

    /**
     * The name a row of a report gives of an invoice or a payment: the name it keeps where the row is about
     * the person it was written for, since a report shows a cell of a person's field by the row's person
     * alone; null where the row is about someone else, such as a household's present payer.
     *
     * @param  Invoice|Payment  $row  The invoice or the payment.
     * @param  Person  $rowPerson  The person the report's row is about.
     */
    public function keptFor(Invoice|Payment $row, Person $rowPerson): ?string
    {
        return $row->payer_person_id === $rowPerson->id ? $this->of($row, $rowPerson) : null;
    }
}
