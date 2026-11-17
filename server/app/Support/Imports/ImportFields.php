<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\Standing;

/**
 * The names an import source gives its records' fields under (docs/design.md MIG-2): the import's own
 * words for what it brings, so the import knows no product. A source maps its system's fields onto
 * these, by a map of its own; a field it does not give is left as it is here.
 *
 * A record of people ({@see ImportedRecord} of the type `people`): its name, required, and where the
 * source has them its email address, its phone number, its day of birth (`Y-m-d`), the source's id for
 * the group of people paid for together that it is in, which is a household here, whether it is the one
 * who pays for that group, the first day it was in that group (`Y-m-d`), the id of its account at a
 * chat transport, and the payment company's own id for a subscription the company runs itself for the
 * person's membership, with the payer's email address there, and the source's id of each group the
 * person is in there, each under `groups.<n>` from 0 with no gap, with the first day they were in it under
 * `groups.<n>.since` (`Y-m-d`) where the source gives one. A record that gives the group's field empty puts the person in no household; one that
 * does not carry the field says nothing of a household, and the person stays where they are. A record of
 * memberships: the source's
 * id for the person who holds it and for its plan, both required, the first day of its paid span and its
 * last paid day (`Y-m-d`), the standing the source gives it, as a {@see Standing} value, for the
 * comparison alone, whether the source counts it as held now (a yes or no; a record that does not carry
 * it is in force), the first day the person ever became a member, as the source says (`Y-m-d`), and
 * whether the source says it renews automatically (a yes or no). The last two are kept as the source's
 * word and never acted on.
 *
 * A record of invoices: the source's id for the person who pays it, required; the type of invoice, as a
 * {@see LedgerInvoiceType} value, where it is given (an invoice raised by hand otherwise); the day it was
 * raised and the day it is due (`Y-m-d`), at least one of them; the day the source voided it (`Y-m-d`),
 * where it did; its currency, the organization's where
 * it is not given; what the source says was paid of it, and what the source says it comes to, each in
 * minor units, for the comparison alone; and its
 * lines, each under `lines.<n>.` from 0 with no gap: its words and its amount before tax in minor units,
 * both required, its type as an {@see InvoiceLineType} value (a fee otherwise), the first and last day of
 * the term it pays for (`Y-m-d`), and each tax on it under `lines.<n>.taxes.<m>.`: its name, its rate in
 * millionths and its amount in minor units. A record of payments: the source's id for the person who
 * paid, its amount in minor units, the day it was received (`Y-m-d`) and how it was paid, as a
 * {@see LedgerPaymentMethod} value, each required; its currency; the payment company's own id for it and
 * the last four digits of the card, where the source has them; a note; what the source says was given
 * back of it, in minor units, for the comparison alone; what type of payment it is,
 * where the source says (`donation` for a donation's, which is not brought; any other pays invoices or is
 * a credit); and the source's ids of the invoices it pays, in order, each under `pays.<n>` from 0, with
 * the amount the source allocated to each under `pays.<n>.amount`, in minor units, where it gives one. Of a card nothing but its last four digits is
 * ever taken: a record that holds more is refused whole.
 *
 * A record of groups: the name of the group, under {@see NAME}, where the source gives one.
 */
final readonly class ImportFields
{
    public const string NAME = 'name';

    public const string EMAIL = 'email';

    public const string PHONE = 'phone';

    public const string DATE_OF_BIRTH = 'dateOfBirth';

    public const string HOUSEHOLD_REFERENCE = 'householdRef';

    public const string HOUSEHOLD_PAYER = 'householdPayer';

    public const string HOUSEHOLD_SINCE = 'householdSince';

    public const string CHAT_ACCOUNT = 'chatAccount';

    /** The payment company's own id for a subscription it runs itself for the person's membership (MIG-36). */
    public const string SUBSCRIPTION_REFERENCE = 'subscriptionReference';

    /** The payer's email address at the payment company, for that subscription. */
    public const string SUBSCRIPTION_PAYER_EMAIL = 'subscriptionPayerEmail';

    /** The groups a person is in at the source, each under {@see groupField()}, with its first day under {@see groupSinceField()}. */
    public const string GROUPS = 'groups';

    public const string PERSON_REFERENCE = 'personRef';

    public const string PLAN_REFERENCE = 'planRef';

    public const string STARTS_ON = 'startsOn';

    public const string PAID_THROUGH = 'paidThrough';

    public const string STANDING = 'standing';

    /** Whether the source counts a membership as held now: a yes or no; a record that does not carry it is in force. */
    public const string IN_FORCE = 'inForce';

    /** The first day the person ever became a member, as the source says, `Y-m-d`: kept, never acted on. */
    public const string MEMBER_SINCE = 'memberSince';

    /** Whether the source says a membership renews automatically: a yes or no, kept and never acted on. */
    public const string RENEWS_AUTOMATICALLY = 'renewsAutomatically';

    public const string INVOICE_TYPE = 'invoiceType';

    public const string RAISED_ON = 'raisedOn';

    public const string DUE_ON = 'dueOn';

    public const string CURRENCY = 'currency';

    public const string PAID_AMOUNT = 'paidAmount';

    /** What the source says an invoice comes to, in minor units, for the comparison alone, as {@see PAID_AMOUNT} is. */
    public const string TOTAL = 'total';

    /** What the source says was given back of a payment, in minor units, for the comparison alone. */
    public const string REFUNDED_AMOUNT = 'refundedAmount';

    public const string AMOUNT = 'amount';

    public const string RECEIVED_ON = 'receivedOn';

    public const string PAYMENT_METHOD = 'paymentMethod';

    public const string COMPANY_REFERENCE = 'companyReference';

    public const string CARD_LAST_DIGITS = 'cardLastDigits';

    public const string NOTE = 'note';

    /** What type of payment it is, where the source says. */
    public const string PAYMENT_TYPE = 'paymentType';

    /** The type of a donation's payment, which the import does not bring until donations are brought. */
    public const string DONATION = 'donation';

    /** The day the source voided an invoice, where it did. */
    public const string VOIDED_ON = 'voidedOn';

    /** A line's words, under {@see lineField()}. */
    public const string LINE_WORDS = 'words';

    /** A line's type, under {@see lineField()}. */
    public const string LINE_TYPE = 'type';

    /** A line's amount before tax, under {@see lineField()}. */
    public const string LINE_AMOUNT = 'amount';

    /** The first day of a line's term, under {@see lineField()}. */
    public const string LINE_STARTS_ON = 'termStartsOn';

    /** The last day of a line's term, under {@see lineField()}. */
    public const string LINE_ENDS_ON = 'termEndsOn';

    /** A tax's name, under {@see taxField()}. */
    public const string TAX_NAME = 'name';

    /** A tax's rate in millionths, under {@see taxField()}. */
    public const string TAX_RATE = 'rateMillionths';

    /** A tax's amount, under {@see taxField()}. */
    public const string TAX_AMOUNT = 'amount';

    /** Every name a line of an invoice may carry, under {@see lineField()}. */
    public const array INVOICE_LINES = [self::LINE_WORDS, self::LINE_TYPE, self::LINE_AMOUNT, self::LINE_STARTS_ON, self::LINE_ENDS_ON];

    /** Every name of a record of invoices that is not a line's. */
    public const array INVOICES = [self::PERSON_REFERENCE, self::INVOICE_TYPE, self::RAISED_ON, self::DUE_ON, self::CURRENCY, self::PAID_AMOUNT, self::TOTAL, self::VOIDED_ON];

    /** Every name of a record of payments that is not an invoice it pays. */
    public const array PAYMENTS = [self::PERSON_REFERENCE, self::AMOUNT, self::RECEIVED_ON, self::PAYMENT_METHOD, self::CURRENCY, self::COMPANY_REFERENCE, self::CARD_LAST_DIGITS, self::NOTE, self::REFUNDED_AMOUNT, self::PAYMENT_TYPE];

    /** The most lines, taxes on a line, or invoices a payment pays, that a record is read for. */
    public const int MOST_ITEMS = 200;

    /** Every name a record of people may carry: its groups each under {@see groupField()}. */
    public const array PEOPLE = [self::NAME, self::EMAIL, self::PHONE, self::DATE_OF_BIRTH, self::HOUSEHOLD_REFERENCE, self::HOUSEHOLD_PAYER, self::HOUSEHOLD_SINCE, self::CHAT_ACCOUNT, self::SUBSCRIPTION_REFERENCE, self::SUBSCRIPTION_PAYER_EMAIL, self::GROUPS];

    /** Every name a record of memberships may carry. */
    public const array MEMBERSHIPS = [self::PERSON_REFERENCE, self::PLAN_REFERENCE, self::STARTS_ON, self::PAID_THROUGH, self::STANDING, self::IN_FORCE, self::MEMBER_SINCE, self::RENEWS_AUTOMATICALLY];

    /**
     * A field as text with something in it, or null: a number is taken as its digits.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $name  The field.
     */
    public static function text(array $fields, string $name): ?string
    {
        $value = $fields[$name] ?? null;
        if (is_int($value)) {
            return (string) $value;
        }
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    /**
     * A field as a day, `Y-m-d`.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $name  The field.
     * @return string|false|null The day; null when it is not given; false when it is given and is not a day.
     */
    public static function day(array $fields, string $name): string|false|null
    {
        $value = self::text($fields, $name);
        if ($value === null) {
            return null;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $day !== false && $day->format('Y-m-d') === $value ? $value : false;
    }

    /**
     * The name of a field of a line of an invoice: `lines.<n>.<name>`.
     *
     * @param  int  $line  The line, from 0.
     * @param  string  $name  One of {@see INVOICE_LINES}.
     */
    public static function lineField(int $line, string $name): string
    {
        return "lines.{$line}.{$name}";
    }

    /**
     * The name of a field of a tax on a line: `lines.<n>.taxes.<m>.<name>`.
     *
     * @param  int  $line  The line, from 0.
     * @param  int  $tax  The tax, from 0.
     * @param  string  $name  {@see TAX_NAME}, {@see TAX_RATE} or {@see TAX_AMOUNT}.
     */
    public static function taxField(int $line, int $tax, string $name): string
    {
        return "lines.{$line}.taxes.{$tax}.{$name}";
    }

    /**
     * The name of the field that holds the source's id of an invoice a payment pays: `pays.<n>`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function paysField(int $index): string
    {
        return "pays.{$index}";
    }

    /**
     * The name of the field that holds the amount the source allocated to an invoice a payment pays:
     * `pays.<n>.amount`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function paysAmountField(int $index): string
    {
        return "pays.{$index}.amount";
    }

    /**
     * The name of the field that holds the source's id of a group a person is in: `groups.<n>`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function groupField(int $index): string
    {
        return self::GROUPS.".{$index}";
    }

    /**
     * The name of the field that holds the first day a person was in a group, `Y-m-d`: `groups.<n>.since`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function groupSinceField(int $index): string
    {
        return self::GROUPS.".{$index}.since";
    }

    /**
     * A field as a whole count of minor units: a whole number, or text of digits with a minus before
     * them for an amount below nothing.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $name  The field.
     * @return int|false|null The amount; null when it is not given; false when it is given and is not one.
     */
    public static function amount(array $fields, string $name): int|false|null
    {
        $value = $fields[$name] ?? null;
        if (is_int($value)) {
            return $value;
        }
        $text = self::text($fields, $name);
        if ($text === null) {
            return is_float($value) || is_bool($value) ? false : null;
        }
        if (preg_match('/^-?\d{1,15}$/', $text) !== 1) {
            return false;
        }

        return (int) $text;
    }
}
