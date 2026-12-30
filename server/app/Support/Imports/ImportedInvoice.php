<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;

/**
 * An invoice as a source gives it (MIG-2, PAY-5, PAY-68), read from a record by
 * {@see ImportFields}: who pays it, its type, its days, and its lines as the ledger takes them, each with
 * the taxes on it as the source worked them out. Nothing is priced again: the source's own figures are
 * what is brought. An invoice the source voided needs no line, since it is never brought: it is read for
 * its payer and its days alone. What the source says it comes to, where it says, is the figure the
 * comparison counts for it; its lines' figures otherwise.
 */
final readonly class ImportedInvoice
{
    /**
     * @param  string  $externalId  The source's id for it.
     * @param  string  $personReference  The source's id for the person who pays it.
     * @param  LedgerInvoiceType  $type  Where it came from.
     * @param  ?string  $raisedOn  The day it was raised, `Y-m-d`; null when the source gives none.
     * @param  string  $dueOn  The day it is due, `Y-m-d`: the day it was raised where the source gives no other.
     * @param  string  $currency  Its currency.
     * @param  ?int  $paidAtSource  What the source says was paid of it, in minor units; null when it does not say.
     * @param  list<PricedLine>  $lines  Its lines, in order.
     * @param  ?string  $voidedOn  The day the source voided it, `Y-m-d`; null while it stands.
     * @param  ?int  $totalAtSource  What the source says it comes to, in minor units; null when it does not say.
     * @param  ?string  $number  The number the source names it by to people; null where it gives none.
     */
    public function __construct(
        public string $externalId,
        public string $personReference,
        public LedgerInvoiceType $type,
        public ?string $raisedOn,
        public string $dueOn,
        public string $currency,
        public ?int $paidAtSource,
        public array $lines,
        public ?string $voidedOn = null,
        public ?int $totalAtSource = null,
        public ?string $number = null,
    ) {}

    /**
     * What it comes to: every line with its taxes.
     */
    public function total(): int
    {
        return array_sum(array_map(static fn (PricedLine $line): int => $line->total()->amount, $this->lines));
    }

    /**
     * What the source says it comes to: its own figure where it gives one, else what its lines come to.
     */
    public function sourceTotal(): int
    {
        return $this->totalAtSource ?? $this->total();
    }

    /**
     * What is still owed of it at the source: what the source says it comes to less what the source says
     * was paid, never below nothing; all of it where the source does not say what was paid.
     */
    public function owedAtSource(): int
    {
        return max(0, $this->sourceTotal() - ($this->paidAtSource ?? 0));
    }

    /**
     * Read a record of invoices.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency, for a record that names none.
     * @param  string  $forId  What each line is for, as the ledger keeps it: the public id of its payer here, as
     *                         a fee raised by hand names.
     * @return self|ImportRowProblem The invoice, or why the record cannot be one.
     */
    public static function from(ImportedRecord $record, string $currency, string $forId): self|ImportRowProblem
    {
        if (ImportRowProblem::holdsCardNumber($record)) {
            return ImportRowProblem::cardDetails('This invoice');
        }

        return self::read($record, $currency, $forId);
    }

    /**
     * What a record of invoices says it comes to and what is owed of it, in minor units, read whatever
     * else it holds, since an amount is no part of a card: for the comparison's totals of the source even
     * where the record is refused. Nothing of it is kept. Null where it cannot be read as an invoice, or
     * the source voided it, which leaves it out of what is invoiced.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency, for a record that names none.
     * @return ?array{0: int, 1: int} What it comes to, and what is owed of it.
     */
    public static function figuresOf(ImportedRecord $record, string $currency): ?array
    {
        $read = self::read($record, $currency, 'figures');

        return $read instanceof self && $read->voidedOn === null ? [$read->sourceTotal(), $read->owedAtSource()] : null;
    }

    /**
     * What an outline of an invoice says it comes to and what is owed of it, in minor units, from the
     * source's own figures alone, since an outline carries no line: for the comparison's totals of the
     * source. Nothing of it is kept. Null where the outline gives no total that is an amount, or the source
     * voided it.
     *
     * @param  ImportedRecord  $outline  The outline.
     * @return ?array{0: int, 1: int} What it comes to, and what is owed of it.
     */
    public static function outlineFiguresOf(ImportedRecord $outline): ?array
    {
        $total = ImportFields::amount($outline->fields, ImportFields::TOTAL);
        $paid = ImportFields::amount($outline->fields, ImportFields::PAID_AMOUNT);
        if (! is_int($total) || $paid === false || self::voidedIn($outline)) {
            return null;
        }

        return [$total, max(0, $total - ($paid ?? 0))];
    }

    /**
     * Whether a record of invoices, in full or as an outline, carries the day the source voided it.
     *
     * @param  ImportedRecord  $record  The record.
     */
    public static function voidedIn(ImportedRecord $record): bool
    {
        return is_string(ImportFields::day($record->fields, ImportFields::VOIDED_ON));
    }

    /**
     * Read a record of invoices, its card check made or not by the caller.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency, for a record that names none.
     * @param  string  $forId  What each line is for.
     */
    private static function read(ImportedRecord $record, string $currency, string $forId): self|ImportRowProblem
    {
        $fields = $record->fields;
        $person = ImportFields::text($fields, ImportFields::PERSON_REFERENCE);
        if ($person === null) {
            return new ImportRowProblem('This invoice does not name the person who pays it, so it is not brought.');
        }
        $typeText = ImportFields::text($fields, ImportFields::INVOICE_TYPE);
        $type = $typeText === null ? LedgerInvoiceType::ByHand : LedgerInvoiceType::tryFrom($typeText);
        if ($type === null) {
            return new ImportRowProblem('This invoice\'s type is not a type of invoice here, so it is not brought. The field map may not read its type.');
        }
        $raisedOn = ImportFields::day($fields, ImportFields::RAISED_ON);
        $dueOn = ImportFields::day($fields, ImportFields::DUE_ON);
        $voidedOn = ImportFields::day($fields, ImportFields::VOIDED_ON);
        if ($raisedOn === false || $dueOn === false || $voidedOn === false) {
            return new ImportRowProblem('One of this invoice\'s days is not a day, so it is not brought.');
        }
        $due = $dueOn ?? $raisedOn;
        if ($due === null) {
            return new ImportRowProblem('This invoice carries neither the day it was created nor the day it is due, so it is not brought.');
        }
        $code = ImportFields::text($fields, ImportFields::CURRENCY) ?? $currency;
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            return new ImportRowProblem('This invoice\'s currency is not a currency\'s code, so it is not brought.');
        }
        $paid = ImportFields::amount($fields, ImportFields::PAID_AMOUNT);
        if ($paid === false) {
            return new ImportRowProblem('What this invoice says was paid of it is not an amount, so it is not brought.');
        }
        $total = ImportFields::amount($fields, ImportFields::TOTAL);
        if ($total === false) {
            return new ImportRowProblem('What this invoice says it comes to is not an amount, so it is not brought.');
        }
        $lines = self::lines($fields, $code, $forId);
        if ($lines instanceof ImportRowProblem) {
            return $lines;
        }
        if ($lines === [] && $voidedOn === null) {
            return new ImportRowProblem('This invoice has no line, so it is not brought.');
        }

        return new self($record->externalId, $person, $type, $raisedOn, $due, $code, $paid, $lines, $voidedOn, $total, ImportFields::text($fields, ImportFields::NUMBER));
    }

    /**
     * The lines of a record, in order: each under `lines.<n>.` from 0, until the first that carries
     * neither words nor an amount; none where the first carries neither.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $currency  Its currency.
     * @param  string  $forId  What each line is for.
     * @return list<PricedLine>|ImportRowProblem
     */
    private static function lines(array $fields, string $currency, string $forId): array|ImportRowProblem
    {
        $lines = [];
        for ($index = 0; $index < ImportFields::MOST_ITEMS; $index++) {
            $words = ImportFields::text($fields, ImportFields::lineField($index, ImportFields::LINE_WORDS));
            $amount = ImportFields::amount($fields, ImportFields::lineField($index, ImportFields::LINE_AMOUNT));
            if ($words === null && $amount === null) {
                break;
            }
            if ($words === null || $amount === null || $amount === false) {
                return new ImportRowProblem('Line '.($index + 1).' of this invoice does not carry both its words and its amount, so the invoice is not brought.');
            }
            $typeText = ImportFields::text($fields, ImportFields::lineField($index, ImportFields::LINE_TYPE));
            $type = $typeText === null ? InvoiceLineType::Fee : InvoiceLineType::tryFrom($typeText);
            if ($type === null) {
                return new ImportRowProblem('Line '.($index + 1).' of this invoice is of a type there is no line of here, so the invoice is not brought.');
            }
            $term = self::term($fields, $index);
            if ($term instanceof ImportRowProblem) {
                return $term;
            }
            $taxes = self::taxes($fields, $index, $currency);
            if ($taxes instanceof ImportRowProblem) {
                return $taxes;
            }
            try {
                $lines[] = new PricedLine(new DueItem($type, $forId, $words, new Money($amount, $currency), $term), [], $taxes);
            } catch (\InvalidArgumentException) {
                return new ImportRowProblem('The taxes on line '.($index + 1).' of this invoice do not lie on the side of nothing its amount does, so the invoice is not brought.');
            }
        }

        return $lines;
    }

    /**
     * The term a line pays for, where it gives one.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  int  $index  The line.
     */
    private static function term(array $fields, int $index): LineTerm|ImportRowProblem|null
    {
        $starts = ImportFields::day($fields, ImportFields::lineField($index, ImportFields::LINE_STARTS_ON));
        $ends = ImportFields::day($fields, ImportFields::lineField($index, ImportFields::LINE_ENDS_ON));
        if ($starts === null && $ends === null) {
            return null;
        }
        if (! is_string($starts) || ! is_string($ends) || $ends < $starts) {
            return new ImportRowProblem('The term of line '.($index + 1).' of this invoice is not two days, the last on or after the first, so the invoice is not brought.');
        }

        return new LineTerm($starts, $ends);
    }

    /**
     * The taxes on a line, in order: each under `lines.<n>.taxes.<m>.` from 0.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  int  $index  The line.
     * @param  string  $currency  Its currency.
     * @return list<LineTax>|ImportRowProblem
     */
    private static function taxes(array $fields, int $index, string $currency): array|ImportRowProblem
    {
        $taxes = [];
        for ($tax = 0; $tax < ImportFields::MOST_ITEMS; $tax++) {
            $name = ImportFields::text($fields, ImportFields::taxField($index, $tax, ImportFields::TAX_NAME));
            $rate = ImportFields::amount($fields, ImportFields::taxField($index, $tax, ImportFields::TAX_RATE));
            $amount = ImportFields::amount($fields, ImportFields::taxField($index, $tax, ImportFields::TAX_AMOUNT));
            if ($name === null && $rate === null && $amount === null) {
                break;
            }
            if ($name === null || ! is_int($rate) || $rate < 0 || ! is_int($amount)) {
                return new ImportRowProblem('A tax on line '.($index + 1).' of this invoice does not carry its name, its rate and its amount, so the invoice is not brought.');
            }
            $taxes[] = new LineTax($name, $rate, new Money($amount, $currency));
        }

        return $taxes;
    }
}
