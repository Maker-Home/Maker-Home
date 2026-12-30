<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Support\Integrations\PaymentFields;

/**
 * A payment as a source gives it (MIG-2, PAY-1, PAY-5), read from a record by
 * {@see ImportFields}: who paid, how much, when and how, the payment company's own id for it and the
 * card's last four digits where the source has them, whether it is a donation's, and the source's ids of
 * the invoices it pays, in order, each with the amount the source allocated to it where it gives one; and
 * each refund that gave back part of it, with what it gave back of this payment and the day it did. Of
 * a card nothing else is ever taken: a record that holds what could be a card's number in any of its
 * fields, or anything but four digits where the last digits belong, is refused whole and nothing of it is
 * kept.
 */
final readonly class ImportedPayment
{
    /** How many of a card's last digits are kept. */
    public const int CARD_DIGITS = 4;

    /**
     * @param  string  $externalId  The source's id for it.
     * @param  string  $personReference  The source's id for the person who paid.
     * @param  int  $amount  How much, in minor units, above nothing.
     * @param  string  $currency  Its currency.
     * @param  string  $receivedOn  The day it was received, `Y-m-d`.
     * @param  LedgerPaymentMethod  $method  How it was paid.
     * @param  ?string  $providerReference  The payment company's own id for it; null where the source has none.
     * @param  ?string  $cardLastDigits  The card's last four digits; null where the source has none.
     * @param  ?string  $note  A note, as the source keeps it.
     * @param  list<array{0: string, 1: ?int}>  $allocations  The source's ids of the invoices it pays, in
     *                                                        order, each once, with the amount in minor units
     *                                                        the source allocated to it; null where it gives none.
     * @param  bool  $donation  Whether the source says it is a donation's payment.
     * @param  list<array{0: string, 1: int, 2: string}>  $refunds  Each refund that gave back part of it, in
     *                                                              the source's order, each once: the source's id
     *                                                              for the refund, what it gave back of this
     *                                                              payment in minor units, above nothing, and the
     *                                                              day it did, `Y-m-d`.
     * @param  list<string>  $refundsNotGivenWhole  The source's ids of the refunds of it that do not carry what
     *                                              they gave back and the day they did, which are not brought
     *                                              and are listed; the payment is brought all the same.
     * @param  ?string  $number  The number the source names it by to people; null where it gives none.
     */
    public function __construct(
        public string $externalId,
        public string $personReference,
        public int $amount,
        public string $currency,
        public string $receivedOn,
        public LedgerPaymentMethod $method,
        public ?string $providerReference,
        public ?string $cardLastDigits,
        public ?string $note,
        public array $allocations,
        public bool $donation = false,
        public array $refunds = [],
        public array $refundsNotGivenWhole = [],
        public ?string $number = null,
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
     * whatever else it holds, since an amount is no part of a card: for the comparison's count of the
     * source. Null where it says nothing was, or gives no amount above nothing.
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
        return ImportFields::text($record->fields, ImportFields::PAYMENT_TYPE) === ImportFields::DONATION;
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
            return ImportRowProblem::cardDetails('This payment');
        }
        $digits = ImportFields::text($fields, ImportFields::CARD_LAST_DIGITS);
        if ($digits !== null && preg_match('/^\d{'.self::CARD_DIGITS.'}$/', $digits) !== 1) {
            // A whole number, or the last digits with a security code beside them: nothing of the record is kept.
            return ImportRowProblem::cardDetails('This payment');
        }
        $company = ImportFields::text($fields, ImportFields::PROVIDER_REFERENCE);
        if ($company !== null && ! PaymentFields::isProviderRecordId($company)) {
            return new ImportRowProblem('This payment\'s id at the payment company is not one, so it is not brought.');
        }
        $person = ImportFields::text($fields, ImportFields::PERSON_REFERENCE);
        if ($person === null) {
            return new ImportRowProblem('This payment does not name the person who made it, so it is not brought.');
        }
        $amount = ImportFields::amount($fields, ImportFields::AMOUNT);
        if (! is_int($amount) || $amount <= 0) {
            return new ImportRowProblem('This payment\'s amount is not greater than zero, so it is not brought.');
        }
        $receivedOn = ImportFields::day($fields, ImportFields::RECEIVED_ON);
        if (! is_string($receivedOn)) {
            return new ImportRowProblem('This payment does not carry the day it was received, so it is not brought.');
        }
        $methodText = ImportFields::text($fields, ImportFields::PAYMENT_METHOD);
        $method = $methodText === null ? null : LedgerPaymentMethod::tryFrom($methodText);
        if ($method === null) {
            return new ImportRowProblem('This payment gives no payment method known here, so it is not brought. The field map may not read its method.');
        }
        $code = ImportFields::text($fields, ImportFields::CURRENCY) ?? $currency;
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            return new ImportRowProblem('This payment\'s currency is not a currency\'s code, so it is not brought.');
        }
        $allocations = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS; $index++) {
            $reference = ImportFields::text($fields, ImportFields::paysField($index));
            if ($reference === null) {
                break;
            }
            $part = ImportFields::amount($fields, ImportFields::paysAmountField($index));
            if ($part === false || (is_int($part) && $part <= 0)) {
                return new ImportRowProblem('What this payment allocates to one of its invoices is not an amount greater than zero, so it is not brought.');
            }
            if (isset($allocations[$reference])) {
                $before = $allocations[$reference][1];
                $allocations[$reference][1] = $before === null || $part === null ? null : $before + $part;

                continue;
            }
            $allocations[$reference] = [$reference, $part];
        }

        [$refunds, $notWhole] = self::refunds($fields);

        return new self($record->externalId, $person, $amount, $code, $receivedOn, $method, $company, $digits, ImportFields::text($fields, ImportFields::NOTE), array_values($allocations), ImportFields::text($fields, ImportFields::PAYMENT_TYPE) === ImportFields::DONATION, $refunds, $notWhole, ImportFields::text($fields, ImportFields::NUMBER));
    }

    /**
     * The refunds that gave back part of a payment, in order: each under `refunds.<n>.` from 0, until the
     * first that names no refund. A refund named twice is the one share: what each gave back is added up,
     * and the first day is kept. One that does not carry what it gave back, above nothing, and the day it
     * did is answered apart, by its id, so the payment and the term it paid still come (MIG-2).
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @return array{0: list<array{0: string, 1: int, 2: string}>, 1: list<string>} The refunds, and the ids of those not given whole.
     */
    private static function refunds(array $fields): array
    {
        $refunds = [];
        $notWhole = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS; $index++) {
            $id = ImportFields::text($fields, ImportFields::refundField($index, ImportFields::REFUND_ID));
            if ($id === null) {
                break;
            }
            $amount = ImportFields::amount($fields, ImportFields::refundField($index, ImportFields::REFUND_AMOUNT));
            $day = ImportFields::day($fields, ImportFields::refundField($index, ImportFields::REFUND_GIVEN_BACK_ON));
            if (! is_int($amount) || $amount <= 0 || ! is_string($day)) {
                $notWhole[$id] = $id;

                continue;
            }
            $refunds[$id] = isset($refunds[$id]) ? [$id, $refunds[$id][1] + $amount, $refunds[$id][2]] : [$id, $amount, $day];
        }
        foreach ($notWhole as $id) {
            unset($refunds[$id]);
        }

        return [array_values($refunds), array_values($notWhole)];
    }
}
