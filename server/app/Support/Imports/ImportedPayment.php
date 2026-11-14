<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Support\Integrations\PaymentFields;

/**
 * A payment as a source gives it (docs/design.md MIG-2, PAY-1, PAY-5), read from a record by
 * {@see ImportFields}: who paid, how much, when and how, the payment company's own id for it and the
 * card's last four digits where the source has them, whether it is a donation's, and the source's ids of
 * the invoices it pays, in order, each with the amount the source allocated to it where it gives one. Of
 * a card nothing else is ever taken: a record that holds what could be a card's number in any of its
 * fields, or anything but four digits where the last digits belong, is refused whole and nothing of it is
 * kept.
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
     * @param  list<array{0: string, 1: ?int}>  $allocations  The source's ids of the invoices it pays, in
     *                                                        order, each once, with the amount in minor units
     *                                                        the source allocated to it; null where it gives none.
     * @param  bool  $donation  Whether the source says it is a donation's payment.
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
        public array $allocations,
        public bool $donation = false,
    ) {}

    /**
     * The source's ids of the invoices it pays, in order.
     *
     * @return list<string>
     */
    public function invoiceReferences(): array
    {
        return array_map(static fn (array $allocation): string => $allocation[0], $this->allocations);
    }

    /**
     * What a record of payments says it comes to, in minor units, read before anything else of it, since
     * an amount is no part of a card: for the comparison's totals of the source even where the record is
     * refused. Null where it carries no amount above nothing.
     *
     * @param  ImportedRecord  $record  The record.
     */
    public static function amountOf(ImportedRecord $record): ?int
    {
        $amount = ImportFields::amount($record->fields, ImportFields::AMOUNT);

        return is_int($amount) && $amount > 0 ? $amount : null;
    }

    /**
     * What a record of payments, in full or as an outline, says was given back of it, in minor units, read
     * whatever else it holds, since an amount is no part of a card: for the comparison alone, as nothing
     * brings a refund yet. Null where it says nothing was, or gives no amount above nothing.
     *
     * @param  ImportedRecord  $record  The record.
     */
    public static function refundedOf(ImportedRecord $record): ?int
    {
        $refunded = ImportFields::amount($record->fields, ImportFields::REFUNDED_AMOUNT);

        return is_int($refunded) && $refunded > 0 ? $refunded : null;
    }

    /**
     * Whether a record of payments, in full or as an outline, says it is a donation's.
     *
     * @param  ImportedRecord  $record  The record.
     */
    public static function isDonation(ImportedRecord $record): bool
    {
        return ImportFields::text($record->fields, ImportFields::PAYMENT_KIND) === ImportFields::DONATION;
    }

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
        if (ImportRowProblem::holdsCardNumber($record)) {
            return ImportRowProblem::cardDetails();
        }
        $digits = ImportFields::text($fields, ImportFields::CARD_LAST_DIGITS);
        if ($digits !== null && preg_match('/^\d{'.self::CARD_DIGITS.'}$/', $digits) !== 1) {
            // A whole number, or the last digits with a security code beside them: nothing of the record is kept.
            return ImportRowProblem::cardDetails();
        }
        $company = ImportFields::text($fields, ImportFields::COMPANY_REFERENCE);
        if ($company !== null && ! PaymentFields::isCompanyRecordId($company)) {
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
        $allocations = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS; $index++) {
            $reference = ImportFields::text($fields, ImportFields::paysField($index));
            if ($reference === null) {
                break;
            }
            $part = ImportFields::amount($fields, ImportFields::paysAmountField($index));
            if ($part === false || (is_int($part) && $part <= 0)) {
                return new ImportRowProblem('What it allocates to one of its invoices is not an amount above nothing.');
            }
            if (isset($allocations[$reference])) {
                $before = $allocations[$reference][1];
                $allocations[$reference][1] = $before === null || $part === null ? null : $before + $part;

                continue;
            }
            $allocations[$reference] = [$reference, $part];
        }

        return new self($record->outsideId, $person, $amount, $code, $receivedOn, $method, $company, $digits, ImportFields::text($fields, ImportFields::NOTE), array_values($allocations), ImportFields::text($fields, ImportFields::PAYMENT_KIND) === ImportFields::DONATION);
    }
}
