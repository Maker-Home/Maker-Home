<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Support\Integrations\PaymentFields;

/**
 * A payment as a source gives it (docs/design.md MIG-2, PAY-1, PAY-5), read from a record by
 * {@see ImportFields}: who paid, how much, when and how, the payment company's own id for it and the
 * card's last four digits where the source has them, and the source's ids of the invoices it pays, in
 * order. Of a card nothing else is ever taken: a record that holds what could be a card's number, or
 * anything but four digits where the last digits belong, is refused whole and nothing of it is kept.
 */
final readonly class ImportedPayment
{
    /** How many of a card's last digits are kept. */
    public const int CARD_DIGITS = 4;

    /**
     * @param  string  $outsideId  The source's id for it.
     * @param  string  $personReference  The source's id for the person who paid.
     * @param  int  $amount  How much, in minor units, above nothing.
     * @param  string  $currency  Its currency.
     * @param  string  $receivedOn  The day it was received, `Y-m-d`.
     * @param  LedgerPaymentMethod  $method  How it was paid.
     * @param  ?string  $companyReference  The payment company's own id for it; null where the source has none.
     * @param  ?string  $cardLastDigits  The card's last four digits; null where the source has none.
     * @param  ?string  $note  A note, as the source keeps it.
     * @param  list<string>  $invoiceReferences  The source's ids of the invoices it pays, in order.
     */
    public function __construct(
        public string $outsideId,
        public string $personReference,
        public int $amount,
        public string $currency,
        public string $receivedOn,
        public LedgerPaymentMethod $method,
        public ?string $companyReference,
        public ?string $cardLastDigits,
        public ?string $note,
        public array $invoiceReferences,
    ) {}

    /**
     * Read a record of payments.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency, for a record that names none.
     * @return self|ImportRowProblem The payment, or why the record cannot be one.
     */
    public static function from(ImportedRecord $record, string $currency): self|ImportRowProblem
    {
        $fields = $record->fields;
        if (ImportRowProblem::holdsCardNumber($record, [ImportFields::COMPANY_REFERENCE])) {
            return ImportRowProblem::cardDetails();
        }
        $digits = ImportFields::text($fields, ImportFields::CARD_LAST_DIGITS);
        if ($digits !== null && preg_match('/^\d{'.self::CARD_DIGITS.'}$/', $digits) !== 1) {
            // A whole number, or the last digits with a security code beside them: nothing of the record is kept.
            return ImportRowProblem::cardDetails();
        }
        $company = ImportFields::text($fields, ImportFields::COMPANY_REFERENCE);
        if ($company !== null && ! PaymentFields::isProviderRecordId($company)) {
            return new ImportRowProblem('The payment company\'s id for it is not one.');
        }
        $person = ImportFields::text($fields, ImportFields::PERSON_REFERENCE);
        if ($person === null) {
            return new ImportRowProblem('It does not name the person who paid.');
        }
        $amount = ImportFields::amount($fields, ImportFields::AMOUNT);
        if (! is_int($amount) || $amount <= 0) {
            return new ImportRowProblem('Its amount is not an amount above nothing.');
        }
        $receivedOn = ImportFields::day($fields, ImportFields::RECEIVED_ON);
        if (! is_string($receivedOn)) {
            return new ImportRowProblem('It does not carry the day it was received.');
        }
        $methodText = ImportFields::text($fields, ImportFields::PAYMENT_METHOD);
        $method = $methodText === null ? null : LedgerPaymentMethod::tryFrom($methodText);
        if ($method === null) {
            return new ImportRowProblem('It does not say how it was paid in a way known here. Look at whether the field map gives it.');
        }
        $code = ImportFields::text($fields, ImportFields::CURRENCY) ?? $currency;
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            return new ImportRowProblem('Its currency is not a currency\'s code.');
        }
        $invoices = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS; $index++) {
            $reference = ImportFields::text($fields, ImportFields::paysField($index));
            if ($reference === null) {
                break;
            }
            $invoices[] = $reference;
        }

        return new self($record->outsideId, $person, $amount, $code, $receivedOn, $method, $company, $digits, ImportFields::text($fields, ImportFields::NOTE), array_values(array_unique($invoices)));
    }
}
