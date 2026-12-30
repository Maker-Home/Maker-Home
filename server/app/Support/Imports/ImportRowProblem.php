<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Support\Integrations\PaymentCardDigits;

/**
 * Why a source's record of money cannot be brought (MIG-3): words for an admin that hold
 * nothing of the record, and whether it is refused by a rule here, as a record that holds more of a card
 * than its last digits is (PAY-1), or simply cannot be placed as it stands.
 */
final readonly class ImportRowProblem
{
    /**
     * @param  string  $reason  Why, for an admin; never a value of the record.
     * @param  bool  $refused  Whether a rule here refuses it; false where it cannot be placed as it stands.
     */
    public function __construct(
        public string $reason,
        public bool $refused = false,
    ) {}

    /**
     * The record holds what could be a card's number, or more of a card than its last four digits: it is
     * refused whole, and nothing of it is written anywhere (PAY-1).
     *
     * @param  string  $record  The record in the words of a line: "This invoice", "This payment".
     */
    public static function cardDetails(string $record): self
    {
        return new self("{$record} holds more of a payment card's number than its last four digits, so nothing of it is brought.", true);
    }

    /**
     * Whether a record's id or any of its fields holds what could be a card's number, each read alone by
     * the strict reading ({@see PaymentCardDigits::payerEntry()}): people typed what a source keeps, in a
     * note, in a line's words or in what was mapped to the payment company's id, and a number typed after
     * a word or with its security code run on is still a card's. Every field is read, whatever the import
     * takes it as, so nothing of a card but the last digits is kept from any field. A row refused wrongly
     * is only listed for an admin.
     *
     * @param  ImportedRecord  $record  The record.
     */
    public static function holdsCardNumber(ImportedRecord $record): bool
    {
        $check = PaymentCardDigits::payerEntry();
        if ($check->holds($record->externalId)) {
            return true;
        }
        foreach ($record->fields as $value) {
            if ((is_string($value) || is_int($value)) && $check->holds((string) $value)) {
                return true;
            }
        }

        return false;
    }
}
