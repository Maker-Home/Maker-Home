<?php

declare(strict_types=1);

namespace App\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\Documents\DocumentText;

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
 * `groups.<n>.since` (`Y-m-d`) where the source gives one, and the numbers of the first and the second
 * access card the person carries, which are secrets: read only as an {@see AccessCardNumber}, never
 * logged, listed or shown, and each agreement the source holds the person's signature of, by this
 * system's id for the agreement, each under `signatures.<n>` from 0 with no gap, with the day the source
 * says it was signed under `signatures.<n>.signedOn` (`Y-m-d`) where it gives one. A record that gives the group's field empty puts the person in no household; one that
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
 * back of it, in minor units, for the comparison's count; what type of payment it is,
 * where the source says (`donation` for a donation's, which is not brought; any other pays invoices or is
 * a credit); and the source's ids of the invoices it pays, in order, each under `pays.<n>` from 0, with
 * the amount the source allocated to each under `pays.<n>.amount`, in minor units, where it gives one; and
 * each refund that gave back part of it, under `refunds.<n>.` from 0: the source's id for the refund, what
 * it gave back of this payment in minor units, and the day it did. Of a card nothing but its last four digits is
 * ever taken: a record that holds more is refused whole.
 *
 * A record of groups: the name of the group, under {@see NAME}, and its description, plain text, under
 * {@see DESCRIPTION}, each where the source gives one.
 *
 * A record of plans: its name, required; its description, plain text; its price for one term in minor
 * units and its currency; its term, {@see TERM_MONTHLY}, {@see TERM_YEARLY} or the source's own word for a
 * period a plan here cannot hold (`never`, `quarterly`, `twiceAYear`, `everyNYears` for a count of years
 * other than one); whether that term was read as yearly from a period of some years with no count of them;
 * whether it renews from the day joined, as against on fixed dates; how many people one membership on it
 * covers, not given for a bundle with no limit; and whether an admin approves an application (yes or no
 * each).
 *
 * A record of events: its title; its description, Markdown of the subset a document's text is written in
 * ({@see DocumentText::MARKDOWN}), with no file and no picture; its place, the words
 * of where it is; who it is for, as {@see AUDIENCE_EVERYONE}, {@see AUDIENCE_MEMBERS} or
 * {@see AUDIENCE_ADMINS}; a member's price and a nonmember's, each a whole number of minor units of the
 * organization's currency, 0 for free, or not given; its seat limit, a whole number above zero, or not
 * given; its own first and last moment, each with an offset; each meeting's start and end under
 * {@see meetingField()}, from 0 with no gap; and each tag under {@see tagField()}, from 0 with no gap. Each
 * host, as the source's id for a person, under {@see instructorField()}, and each registration under
 * {@see registrationField()}: its id, the source's id for its person, the guests it brings (a whole number,
 * 0 or more, none where not given), and whether it was canceled (a yes or no, not canceled where not given),
 * each from 0 with no gap, a registration's id marking each. An outline of an event, as the source's list
 * shows it, carries all of these but its description and its meetings, and with them how many are registered
 * and how many were checked in. A record of an event in full carries all of them, with at least one meeting.
 * Which price of the source is which is the source's to say: the import takes the two as given.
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

    /** The number of the first access card a person carries (ACC-6): a secret, read only as an {@see AccessCardNumber}. */
    public const string ACCESS_CARD = 'accessCard';

    /** The number of the second access card a person carries: a secret, as {@see ACCESS_CARD} is. */
    public const string SECOND_ACCESS_CARD = 'secondAccessCard';

    /** The agreements the source holds a person's signature of, each under {@see signatureField()}, with its day under {@see signatureDayField()} (MIG-2). */
    public const string SIGNATURES = 'signatures';

    public const string PERSON_REFERENCE = 'personRef';

    public const string PLAN_REFERENCE = 'planRef';

    public const string STARTS_ON = 'startsOn';

    public const string PAID_THROUGH = 'paidThrough';

    public const string STATUS = 'status';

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

    public const string PROVIDER_REFERENCE = 'providerReference';

    public const string CARD_LAST_DIGITS = 'cardLastDigits';

    public const string NOTE = 'note';

    /** What type of payment it is, where the source says. */
    public const string PAYMENT_TYPE = 'paymentType';

    /** The type of a donation's payment, which the import does not bring until donations are brought. */
    public const string DONATION = 'donation';

    /** The day the source voided an invoice, where it did. */
    public const string VOIDED_ON = 'voidedOn';

    /** The source's id of a refund that gave back part of a payment, under {@see refundField()}. */
    public const string REFUND_ID = 'id';

    /** What that refund gave back of this payment, in minor units, under {@see refundField()}. */
    public const string REFUND_AMOUNT = 'amount';

    /** The day that refund gave it back, `Y-m-d`, under {@see refundField()}. */
    public const string REFUND_GIVEN_BACK_ON = 'givenBackOn';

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
    public const array PAYMENTS = [self::PERSON_REFERENCE, self::AMOUNT, self::RECEIVED_ON, self::PAYMENT_METHOD, self::CURRENCY, self::PROVIDER_REFERENCE, self::CARD_LAST_DIGITS, self::NOTE, self::REFUNDED_AMOUNT, self::PAYMENT_TYPE];

    /** A plan's price for one term, in minor units. */
    public const string PLAN_PRICE = 'price';

    /** A plan's term: {@see TERM_MONTHLY}, {@see TERM_YEARLY}, or the source's own word for a period a plan here cannot hold. */
    public const string PLAN_TERM = 'term';

    /** The term of a plan renewed each month. */
    public const string TERM_MONTHLY = 'monthly';

    /** The term of a plan renewed each year. */
    public const string TERM_YEARLY = 'yearly';

    /** Whether a plan's term was read as yearly because the source gave a period of some years with no count of them. */
    public const string PLAN_TERM_ASSUMED = 'termAssumed';

    /** Whether a plan renews from the day a person joined, as against on fixed dates of the year. */
    public const string PLAN_RENEWS_FROM_JOIN = 'renewsFromJoin';

    /** How many people one membership on a plan covers; not given for a bundle with no limit. */
    public const string PEOPLE_COVERED = 'peopleCovered';

    /** Whether an admin approves an application for a plan. */
    public const string NEEDS_APPROVAL = 'needsApproval';

    /** Every name of a record of plans. */
    public const array PLANS = [self::NAME, self::DESCRIPTION, self::PLAN_PRICE, self::CURRENCY, self::PLAN_TERM, self::PLAN_TERM_ASSUMED, self::PLAN_RENEWS_FROM_JOIN, self::PEOPLE_COVERED, self::NEEDS_APPROVAL];

    /** An event's title. */
    public const string TITLE = 'title';

    /** An event's description, plain text. */
    public const string DESCRIPTION = 'description';

    /** The words of where an event is. */
    public const string PLACE = 'place';

    /** Who an event is for: {@see AUDIENCE_EVERYONE}, {@see AUDIENCE_MEMBERS} or {@see AUDIENCE_ADMINS}. */
    public const string AUDIENCE = 'audience';

    /** An event for everyone. */
    public const string AUDIENCE_EVERYONE = 'everyone';

    /** An event for members. */
    public const string AUDIENCE_MEMBERS = 'members';

    /** An event the source shows to its admins alone. */
    public const string AUDIENCE_ADMINS = 'admins';

    /** A member's price of an event, in minor units, 0 for free. */
    public const string MEMBER_PRICE = 'memberPrice';

    /** A nonmember's price of an event, in minor units, 0 for free. */
    public const string NONMEMBER_PRICE = 'nonmemberPrice';

    /** An event's seat limit, a whole number above zero. */
    public const string SEAT_LIMIT = 'seatLimit';

    /** An event's own first moment, or a meeting's start, with an offset. */
    public const string STARTS_AT = 'startsAt';

    /** An event's own last moment, or a meeting's end, with an offset. */
    public const string ENDS_AT = 'endsAt';

    /** On an outline of an event, how many are registered. */
    public const string REGISTRATION_COUNT = 'registrationCount';

    /** On an outline of an event, how many were checked in. */
    public const string CHECKED_IN_COUNT = 'checkedInCount';

    /** A registration's id at the source, under {@see registrationField()}. */
    public const string REGISTRATION_ID = 'id';

    /** The source's id for a registration's person, under {@see registrationField()}. */
    public const string REGISTRATION_PERSON = 'personRef';

    /** How many guests a registration brings, under {@see registrationField()}. */
    public const string REGISTRATION_GUESTS = 'guests';

    /** Whether a registration was canceled, a yes or no, under {@see registrationField()}. */
    public const string REGISTRATION_CANCELED = 'canceled';

    /** Every name of a record of events that is not a meeting's, a tag's, a host's or a registration's. */
    public const array EVENTS = [self::TITLE, self::DESCRIPTION, self::PLACE, self::AUDIENCE, self::MEMBER_PRICE, self::NONMEMBER_PRICE, self::SEAT_LIMIT, self::STARTS_AT, self::ENDS_AT, self::REGISTRATION_COUNT, self::CHECKED_IN_COUNT];

    /** Every name a registration of an event may carry, under {@see registrationField()}. */
    public const array EVENT_REGISTRATIONS = [self::REGISTRATION_ID, self::REGISTRATION_PERSON, self::REGISTRATION_GUESTS, self::REGISTRATION_CANCELED];

    /** The most lines, taxes on a line, or invoices a payment pays, that a record is read for. */
    public const int MOST_ITEMS = 200;

    /** Every name a record of people may carry: its groups each under {@see groupField()}, its signatures each under {@see signatureField()}. */
    public const array PEOPLE = [self::NAME, self::EMAIL, self::PHONE, self::DATE_OF_BIRTH, self::HOUSEHOLD_REFERENCE, self::HOUSEHOLD_PAYER, self::HOUSEHOLD_SINCE, self::CHAT_ACCOUNT, self::SUBSCRIPTION_REFERENCE, self::SUBSCRIPTION_PAYER_EMAIL, self::GROUPS, self::ACCESS_CARD, self::SECOND_ACCESS_CARD, self::SIGNATURES];

    /** The fields of a record of people that hold an access card's number, the first then the second. */
    public const array ACCESS_CARDS = [self::ACCESS_CARD, self::SECOND_ACCESS_CARD];

    /** Every name a record of memberships may carry. */
    public const array MEMBERSHIPS = [self::PERSON_REFERENCE, self::PLAN_REFERENCE, self::STARTS_ON, self::PAID_THROUGH, self::STATUS, self::IN_FORCE, self::MEMBER_SINCE, self::RENEWS_AUTOMATICALLY];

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
     * The name of a field of a refund that gave back part of a payment: `refunds.<n>.<name>`, with
     * {@see REFUND_ID}, {@see REFUND_AMOUNT} and {@see REFUND_GIVEN_BACK_ON}.
     *
     * @param  int  $index  Its place among the payment's refunds, from 0.
     * @param  string  $name  The field.
     */
    public static function refundField(int $index, string $name): string
    {
        return "refunds.{$index}.{$name}";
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
     * The name of the field that holds this system's id of an agreement the source holds a person's
     * signature of: `signatures.<n>`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function signatureField(int $index): string
    {
        return self::SIGNATURES.".{$index}";
    }

    /**
     * The name of the field that holds the day the source says that agreement was signed, `Y-m-d`:
     * `signatures.<n>.signedOn`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function signatureDayField(int $index): string
    {
        return self::SIGNATURES.".{$index}.signedOn";
    }

    /**
     * A field as a moment with an offset, `Y-m-d\TH:i:sP` with or without a fraction of a second, or with
     * `Z`, in universal time.
     *
     * @param  array<string, string|int|float|bool|null>  $fields  The record's fields.
     * @param  string  $name  The field.
     * @return \DateTimeImmutable|false|null The moment; null when it is not given; false when it is given and is not one.
     */
    public static function moment(array $fields, string $name): \DateTimeImmutable|false|null
    {
        $value = self::text($fields, $name);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return false;
        }
        $moment = \DateTimeImmutable::createFromFormat(str_contains($value, '.') ? 'Y-m-d\TH:i:s.uP' : 'Y-m-d\TH:i:sP', $value);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($moment === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return false;
        }

        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * The name of a field of a meeting of an event: `meetings.<n>.<name>`.
     *
     * @param  int  $index  The meeting, from 0.
     * @param  string  $name  {@see STARTS_AT} or {@see ENDS_AT}.
     */
    public static function meetingField(int $index, string $name): string
    {
        return "meetings.{$index}.{$name}";
    }

    /**
     * The name of the field that holds an event's tag: `tags.<n>`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function tagField(int $index): string
    {
        return "tags.{$index}";
    }

    /**
     * The name of the field that holds the source's id for a host of an event: `instructors.<n>`.
     *
     * @param  int  $index  Its place among them, from 0.
     */
    public static function instructorField(int $index): string
    {
        return "instructors.{$index}";
    }

    /**
     * The name of a field of a registration of an event: `registrations.<n>.<name>`.
     *
     * @param  int  $index  The registration, from 0.
     * @param  string  $name  One of {@see EVENT_REGISTRATIONS}.
     */
    public static function registrationField(int $index, string $name): string
    {
        return "registrations.{$index}.{$name}";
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
