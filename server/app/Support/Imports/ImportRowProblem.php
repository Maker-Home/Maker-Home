<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Integrations\PaymentFields;

/**
 * Why a source's record of money cannot be brought (docs/design.md MIG-3): words for an admin that hold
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
     */
    public static function cardDetails(): self
    {
        return new self('It holds more of a card than its last four digits, so nothing of it is brought. Look at the record at the source.', true);
    }

    /**
     * Whether a record's id or any of its fields holds what could be a card's number, read as text that
     * did not come from a payer ({@see PaymentCardDigits::otherText()}), each field alone. The fields
     * named are left out: a payment company's own id is held to {@see PaymentFields::isProviderRecordId()}
     * instead, which numbers in a card network's range may be.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  list<string>  $except  The fields not read.
     */
    public static function holdsCardNumber(ImportedRecord $record, array $except = []): bool
    {
        $check = PaymentCardDigits::otherText();
        if ($check->holds($record->outsideId)) {
            return true;
        }
        foreach ($record->fields as $name => $value) {
            if (in_array($name, $except, true)) {
                continue;
            }
            if ((is_string($value) || is_int($value)) && $check->holds((string) $value)) {
                return true;
            }
        }

        return false;
    }
}
