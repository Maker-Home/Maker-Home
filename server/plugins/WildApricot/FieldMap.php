<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Support\Imports\ImportFields;

/**
 * Which of the account's contact fields give each of the import's fields ({@see ImportFields}): data the
 * plugin reads from its `fieldMap` setting, never code, since what each field of an account holds is
 * known only once the account has been looked at. No map is shipped, and none is guessed.
 *
 *     {
 *       "people": {
 *         "name": ["FirstName", "LastName"],
 *         "email": "Email",
 *         "dateOfBirth": "Birth date",
 *         "householdRef": "Bundle Id",
 *         "householdPayer": {"from": "Member role", "equals": "<the role's label>"},
 *         "chatAccount": "<the field that holds the chat account's id>"
 *       },
 *       "memberships": {
 *         "planRef": "MembershipLevel.Id",
 *         "startsOn": "Member since",
 *         "paidThrough": "Renewal due",
 *         "standing": {"from": "Status", "values": {"<the account's status>": "good"}}
 *       },
 *       "invoices": {
 *         "personRef": "Contact.Id",
 *         "raisedOn": "DocumentDate",
 *         "paidAmount": "PaidAmount",
 *         "invoiceKind": {"from": "OrderType", "values": {"MembershipRenewal": "renewal"}}
 *       },
 *       "invoiceLines": {
 *         "words": "Notes",
 *         "amount": "Value",
 *         "kind": {"from": "OrderDetailType", "values": {"MemberLevel": "membershipTerm"}}
 *       },
 *       "payments": {
 *         "personRef": "Contact.Id",
 *         "amount": "Value",
 *         "receivedOn": "DocumentDate",
 *         "paymentMethod": {"from": "Tender.Name", "values": {"<the tender's name>": "plugin"}},
 *         "cardLastDigits": "PaymentMethodID",
 *         "paymentKind": {"from": "Type", "values": {"DonationPayment": "donation"}}
 *       }
 *     }
 *
 * Each entry names where a field comes from: a property of the contact as the API gives it, a dotted path
 * into one (`MembershipLevel.Id`), or else one of its field values, by field name or by system code. A
 * list of them is joined with spaces; `equals` makes a yes or no of whether the value is that text;
 * `values` turns the account's values into the import's, and a value it does not name into none. A day
 * is taken as its date alone. `people` must say where the name comes from, and `memberships`, where it
 * is given, where the plan does; a contact with no value there holds no membership. `householdRef` is
 * the bundle a contact is in, which is a household here, and `householdPayer` whether the contact is its
 * coordinator, who pays for it (D194); a contact in no bundle is in no household.
 *
 * `invoices`, `invoiceLines` and `payments`, where given, say the same of an invoice, of each of its
 * lines (`OrderDetails`) and of a payment, by their documented properties ({@see INVOICE_PROPERTIES},
 * {@see INVOICE_LINE_PROPERTIES}, {@see PAYMENT_PROPERTIES}) or a payment's field values. An amount is
 * taken from the account's whole units with two decimals into minor units; the taxes on a line are read
 * from its documented `Taxes` and need no entry; the day an invoice was voided is read from its documented
 * `VoidedDate` and needs no entry either; the invoices a payment pays are its allocations, each with the
 * amount allocated to it; a payment's kind says which are donations'; and a card's last digits are given
 * only for a payment made through a payment company. An invoice needs its
 * payer and its lines' words and amounts, and a payment its payer, amount, day and way of paying.
 *
 * A field a contact does not carry at all is left out of its record, so the import reads it as not
 * given and never as empty: a last paid day that is not given writes no span. A name that is neither one
 * of the contact's documented properties ({@see PROPERTIES}) nor one of the account's fields is a mistake
 * in the map, which {@see unknownNames()} finds, and the source then reads nothing.
 */
final readonly class FieldMap
{
    /** The import's fields that are days, taken as `Y-m-d`. */
    private const array DAYS = [ImportFields::DATE_OF_BIRTH, ImportFields::HOUSEHOLD_SINCE, ImportFields::STARTS_ON, ImportFields::PAID_THROUGH, ImportFields::RAISED_ON, ImportFields::DUE_ON, ImportFields::RECEIVED_ON, ImportFields::LINE_STARTS_ON, ImportFields::LINE_ENDS_ON];

    /** The import's fields that are amounts, which the account writes in whole units with a fraction and the import takes in minor units. */
    private const array AMOUNTS = [ImportFields::PAID_AMOUNT, ImportFields::AMOUNT, ImportFields::LINE_AMOUNT];

    /** How many minor units make one of the account's units: its amounts are written with two decimals. */
    public const int MINOR_UNITS = 100;

    /** The properties the vendor documents on an invoice. */
    public const array INVOICE_PROPERTIES = ['Id', 'Url', 'Value', 'DocumentDate', 'Contact', 'CreatedDate', 'CreatedBy', 'UpdatedDate', 'UpdatedBy', 'DocumentNumber', 'IsPaid', 'PaidAmount', 'OrderType', 'EventRegistration', 'OrderDetails', 'Memo', 'PublicMemo', 'VoidedDate'];

    /** The properties the vendor documents on a line of an invoice. */
    public const array INVOICE_LINE_PROPERTIES = ['Value', 'OrderDetailType', 'Notes', 'Taxes'];

    /** The properties the vendor documents on a payment, beside its field values. */
    public const array PAYMENT_PROPERTIES = ['Id', 'Url', 'Value', 'DocumentDate', 'Contact', 'CreatedDate', 'CreatedBy', 'UpdatedDate', 'UpdatedBy', 'Tender', 'Comment', 'PublicComment', 'AllocatedValue', 'RefundedAmount', 'Type', 'DonationId', 'PaymentMethodID', 'FieldValues'];

    /** The properties the vendor documents on a contact, beside its field values; some only on a member. */
    public const array PROPERTIES = ['Id', 'Url', 'FirstName', 'LastName', 'Organization', 'Email', 'DisplayName', 'ProfileLastUpdated', 'MembershipLevel', 'MembershipEnabled', 'Status', 'IsAccountAdministrator', 'TermsOfUseAccepted', 'FieldValues'];

    /**
     * @param  array<string, FieldSource>  $people  Where each field of a person comes from.
     * @param  array<string, FieldSource>  $memberships  Where each field of a membership comes from; empty when the map reads none.
     * @param  array<string, FieldSource>  $invoices  Where each field of an invoice comes from in the invoice; empty when the map reads none.
     * @param  array<string, FieldSource>  $invoiceLines  Where each field of a line comes from in each of the invoice's lines.
     * @param  array<string, FieldSource>  $payments  Where each field of a payment comes from in the payment; empty when the map reads none.
     */
    public function __construct(
        public array $people,
        public array $memberships,
        public array $invoices = [],
        public array $invoiceLines = [],
        public array $payments = [],
    ) {}

    /**
     * Read the map from the setting's text.
     *
     * @param  ?string  $json  The setting; null when it is not set.
     * @return self|string The map, or why there is none, for an admin.
     */
    public static function read(?string $json): self|string
    {
        if ($json === null || trim($json) === '') {
            return 'The field map, which says which of the account\'s fields give each of the import\'s, is not set, so nothing is read. It is set once the account\'s fields have been surveyed.';
        }
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'The field map is not JSON.';
        }
        if (! is_array($data) || array_diff(array_keys($data), ['people', 'memberships', 'invoices', 'invoiceLines', 'payments']) !== []) {
            return 'The field map is an object of people and, where each is read, memberships, invoices with invoiceLines, and payments.';
        }
        $people = self::section($data['people'] ?? null, ImportFields::PEOPLE, 'people');
        $memberships = array_key_exists('memberships', $data)
            ? self::section($data['memberships'], array_values(array_diff(ImportFields::MEMBERSHIPS, [ImportFields::PERSON_REFERENCE])), 'memberships')
            : [];
        if (is_string($people)) {
            return $people;
        }
        if (is_string($memberships)) {
            return $memberships;
        }
        if (! isset($people[ImportFields::NAME])) {
            return 'The field map does not say where a person\'s name comes from.';
        }
        if ($memberships !== [] && ! isset($memberships[ImportFields::PLAN_REFERENCE])) {
            return 'The field map does not say where a membership\'s plan comes from.';
        }
        $invoices = array_key_exists('invoices', $data) ? self::section($data['invoices'], ImportFields::INVOICES, 'invoices') : [];
        $invoiceLines = array_key_exists('invoiceLines', $data) ? self::section($data['invoiceLines'], ImportFields::INVOICE_LINES, 'invoiceLines') : [];
        $payments = array_key_exists('payments', $data) ? self::section($data['payments'], ImportFields::PAYMENTS, 'payments') : [];
        if (is_string($invoices)) {
            return $invoices;
        }
        if (is_string($invoiceLines)) {
            return $invoiceLines;
        }
        if (is_string($payments)) {
            return $payments;
        }
        if (($invoices !== [] || $invoiceLines !== []) && array_diff([ImportFields::PERSON_REFERENCE], array_keys($invoices)) !== []) {
            return 'The field map does not say where the person who pays an invoice comes from.';
        }
        if ($invoices !== [] && array_diff([ImportFields::LINE_WORDS, ImportFields::LINE_AMOUNT], array_keys($invoiceLines)) !== []) {
            return 'The field map does not say where the words and the amount of an invoice\'s line come from.';
        }
        if ($payments !== [] && array_diff([ImportFields::PERSON_REFERENCE, ImportFields::AMOUNT, ImportFields::RECEIVED_ON, ImportFields::PAYMENT_METHOD], array_keys($payments)) !== []) {
            return 'The field map does not say where a payment\'s person, amount, day and way of paying come from.';
        }

        return new self($people, $memberships, $invoices, $invoiceLines, $payments);
    }

    /**
     * A contact's fields as a person, by the import's names.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     * @return array<string, string|int|bool|null>
     */
    public function person(array $contact): array
    {
        return self::fieldsOf($this->people, $contact);
    }

    /**
     * A contact's fields as a membership, by the import's names; null when the map reads no memberships
     * or the contact holds none.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     * @return ?array<string, string|int|bool|null>
     */
    public function membership(array $contact): ?array
    {
        if ($this->memberships === []) {
            return null;
        }
        $fields = self::fieldsOf($this->memberships, $contact);

        return is_string($fields[ImportFields::PLAN_REFERENCE] ?? null) ? $fields : null;
    }

    /**
     * An invoice's fields by the import's names, with its lines and the taxes the account worked out on
     * each, read from the invoice's documented lines (`OrderDetails`, each with its `Taxes`: `Tax1` and
     * `Tax2`, each with its `Name` and `Rate`, and `CalculatedTax1` and `CalculatedTax2`); null when the map
     * reads no invoices.
     *
     * @param  array<array-key, mixed>  $invoice  The invoice as the API gives it.
     * @return ?array<string, string|int|bool|null>
     */
    public function invoice(array $invoice): ?array
    {
        if ($this->invoices === []) {
            return null;
        }
        $fields = self::fieldsOf($this->invoices, $invoice);
        $voided = $invoice['VoidedDate'] ?? null;
        if (is_string($voided) && preg_match('/^\d{4}-\d{2}-\d{2}/', $voided) === 1) {
            $fields[ImportFields::VOIDED_ON] = substr($voided, 0, 10);
        }
        $details = $invoice['OrderDetails'] ?? [];
        foreach (is_array($details) ? array_values($details) : [] as $index => $detail) {
            if (! is_array($detail) || $index >= ImportFields::MOST_ITEMS) {
                continue;
            }
            foreach (self::fieldsOf($this->invoiceLines, $detail) as $name => $value) {
                $fields[ImportFields::lineField($index, $name)] = $value;
            }
            foreach (self::taxesOf($detail) as $tax => $values) {
                foreach ($values as $name => $value) {
                    $fields[ImportFields::taxField($index, $tax, $name)] = $value;
                }
            }
        }

        return $fields;
    }

    /**
     * A payment's fields by the import's names, with the ids of the invoices it was allocated to, in the
     * order the account lists them, each with the amount allocated to it in minor units; null when the map
     * reads no payments. A card's last digits are given
     * only for a payment made through a payment company: the account keeps a check's number in the same
     * place.
     *
     * @param  array<array-key, mixed>  $payment  The payment as the API gives it.
     * @param  list<array<array-key, mixed>>  $allocations  What it was allocated to, as the API gives them.
     * @return ?array<string, string|int|bool|null>
     */
    public function payment(array $payment, array $allocations): ?array
    {
        if ($this->payments === []) {
            return null;
        }
        $fields = self::fieldsOf($this->payments, $payment);
        if (($fields[ImportFields::PAYMENT_METHOD] ?? null) !== 'plugin') {
            unset($fields[ImportFields::CARD_LAST_DIGITS]);
        }
        $index = 0;
        foreach ($allocations as $allocation) {
            $invoice = is_array($allocation['Invoice'] ?? null) ? ($allocation['Invoice']['Id'] ?? null) : null;
            if (is_int($invoice) && $index < ImportFields::MOST_ITEMS) {
                $value = $allocation['Value'] ?? null;
                $fields[ImportFields::paysField($index)] = (string) $invoice;
                $fields[ImportFields::paysAmountField($index)] = is_int($value) || is_float($value) ? (int) round($value * self::MINOR_UNITS) : null;
                $index++;
            }
        }

        return $fields;
    }

    /**
     * Whether the map reads invoices.
     */
    public function readsInvoices(): bool
    {
        return $this->invoices !== [];
    }

    /**
     * Whether the map reads payments.
     */
    public function readsPayments(): bool
    {
        return $this->payments !== [];
    }

    /**
     * The names the map's sections of invoices, their lines and payments read that are no documented
     * property of what each reads, by the first step of a dotted path: of a payment, beside the field
     * values it carries, which are named here where they are known.
     *
     * @param  ?list<string>  $paymentFieldNames  The names and system codes of a payment's field values; null
     *                                            where no payment is at hand, so a name in the payments'
     *                                            section that is no property may be a field and is not named.
     * @return list<string>
     */
    public function unknownDocumentNames(?array $paymentFieldNames): array
    {
        $unknown = [];
        $sections = [[$this->invoices, self::INVOICE_PROPERTIES, []], [$this->invoiceLines, self::INVOICE_LINE_PROPERTIES, []]];
        if ($paymentFieldNames !== null) {
            $sections[] = [$this->payments, self::PAYMENT_PROPERTIES, $paymentFieldNames];
        }
        foreach ($sections as [$sources, $properties, $fieldNames]) {
            foreach ($sources as $source) {
                foreach ($source->paths as $path) {
                    if (! in_array(explode('.', $path)[0], $properties, true) && ! in_array($path, $fieldNames, true)) {
                        $unknown[] = $path;
                    }
                }
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * The names the map reads that are neither a documented property of a contact, by the first step of a
     * dotted path, nor among the account's fields, in the order the map gives them.
     *
     * @param  list<string>  $fieldNames  The names and system codes of the account's fields.
     * @return list<string>
     */
    public function unknownNames(array $fieldNames): array
    {
        $unknown = [];
        foreach ([...$this->people, ...$this->memberships] as $source) {
            foreach ($source->paths as $path) {
                $first = explode('.', $path)[0];
                if (! in_array($first, self::PROPERTIES, true) && ! in_array($path, $fieldNames, true)) {
                    $unknown[] = $path;
                }
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * One section of the map.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The section as decoded: an object of entries.
     * @param  list<string>  $names  The import's fields it may give.
     * @param  string  $section  Its name, for the message.
     * @return array<string, FieldSource>|string The entries, or what is wrong.
     */
    private static function section(mixed $value, array $names, string $section): array|string
    {
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            return "The field map's {$section} is not an object of the import's fields.";
        }
        $sources = [];
        foreach ($value as $name => $entry) {
            $name = (string) $name;
            if (! in_array($name, $names, true)) {
                return "The field map's {$section} names {$name}, which the import does not take.";
            }
            $source = FieldSource::read($entry);
            if ($source === null) {
                return "The field map's {$section} says where {$name} comes from in a way it cannot read.";
            }
            $sources[$name] = $source;
        }

        return $sources;
    }

    /**
     * A contact's fields by the entries of one section, leaving out each field it does not carry.
     *
     * @param  array<string, FieldSource>  $sources  The entries.
     * @param  array<array-key, mixed>  $contact  The contact.
     * @return array<string, string|int|bool|null>
     */
    private static function fieldsOf(array $sources, array $contact): array
    {
        $fields = [];
        foreach ($sources as $name => $source) {
            if (! $source->carriedBy($contact)) {
                continue;
            }
            $value = $source->valueIn($contact);
            if (is_string($value) && in_array($name, self::DAYS, true)) {
                $value = preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 ? substr($value, 0, 10) : $value;
            }
            $fields[$name] = in_array($name, self::AMOUNTS, true) ? self::minorUnits($value) : $value;
        }

        return $fields;
    }

    /**
     * The taxes the account worked out on one line, each by the import's names: `Tax1` and `Tax2`, where
     * the line carries them, each with its name, its rate (a percentage, taken in millionths) and its
     * amount (`CalculatedTax1`, `CalculatedTax2`, taken in minor units).
     *
     * @param  array<array-key, mixed>  $line  The line as the API gives it.
     * @return list<array<string, string|int|null>>
     */
    private static function taxesOf(array $line): array
    {
        $taxes = $line['Taxes'] ?? null;
        if (! is_array($taxes)) {
            return [];
        }
        $found = [];
        foreach ([1, 2] as $number) {
            $tax = $taxes['Tax'.$number] ?? null;
            if (! is_array($tax) || ! is_string($tax['Name'] ?? null)) {
                continue;
            }
            $rate = $tax['Rate'] ?? null;
            $amount = $taxes['CalculatedTax'.$number] ?? null;
            $found[] = [
                ImportFields::TAX_NAME => $tax['Name'],
                ImportFields::TAX_RATE => is_int($rate) || is_float($rate) ? (int) round($rate * 10000) : null,
                ImportFields::TAX_AMOUNT => is_int($amount) || is_float($amount) ? (int) round($amount * self::MINOR_UNITS) : null,
            ];
        }

        return $found;
    }

    /**
     * An amount as the account writes it, in whole units with at most two decimals, as a whole count of
     * minor units; anything else is left as it is, for the import to refuse.
     *
     * @param  string|bool|null  $value  The value as read.
     */
    private static function minorUnits(string|bool|null $value): string|int|bool|null
    {
        if (! is_string($value) || preg_match('/^(-?)(\d{1,13})(?:\.(\d{1,2}))?$/', $value, $parts) !== 1) {
            return $value;
        }
        $units = (int) $parts[2] * self::MINOR_UNITS + (int) str_pad($parts[3] ?? '', 2, '0');

        return $parts[1] === '-' ? -$units : $units;
    }
}
