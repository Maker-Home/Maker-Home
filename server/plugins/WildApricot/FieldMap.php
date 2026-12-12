<?php

declare(strict_types=1);

namespace Plugins\WildApricot;

use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\MembershipStatus;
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
 *         "householdRef": "Bundle ID",
 *         "householdPayer": {"from": "Member role", "equals": "<the coordinator's role>"},
 *         "chatAccount": {"from": "<the field that holds the chat account's id>", "matches": "<the id's shape>"},
 *         "subscriptionReference": {"from": "<the field that holds the subscription's id>", "matches": "<the id's shape>"},
 *         "subscriptionPayerEmail": "<the field that holds the payer's email address there>",
 *         "groups": "Group participation",
 *         "accessCard": "<the field that holds the first card's number>",
 *         "secondAccessCard": "<the field that holds the second card's number>",
 *         "signatures": {"<the agreement's id here>": "<the field that says the contact signed it>"}
 *       },
 *       "memberships": {
 *         "planRef": "MembershipLevel.Id",
 *         "paidThrough": "Renewal due",
 *         "inForce": "MembershipEnabled",
 *         "memberSince": "Member since",
 *         "renewsAutomatically": {"from": "MemberRenewalType", "equals": "Automatic", "falseValues": ["<each value of a contact that does not renew automatically>"]},
 *         "status": {"from": "Status", "values": {"<the account's status>": "good"}}
 *       },
 *       "invoices": {
 *         "personRef": "Contact.Id",
 *         "raisedOn": "DocumentDate",
 *         "paidAmount": "PaidAmount",
 *         "total": "Value",
 *         "invoiceType": {"from": "OrderType", "values": {"MembershipRenewal": "renewal", "MembershipApplication": "joining"}}
 *       },
 *       "invoiceLines": {
 *         "words": "Notes",
 *         "amount": "Value",
 *         "type": {"from": "OrderDetailType", "values": {"MemberLevel": "membershipTerm"}}
 *       },
 *       "payments": {
 *         "personRef": "Contact.Id",
 *         "amount": "Value",
 *         "receivedOn": "DocumentDate",
 *         "paymentMethod": {"from": "Tender.Name", "values": {"<the tender's name>": "plugin"}},
 *         "cardLastDigits": "PaymentMethodID",
 *         "note": "PublicComment",
 *         "refundedAmount": "RefundedAmount",
 *         "paymentType": {"from": "Type", "values": {"DonationPayment": "donation"}}
 *       }
 *     }
 *
 * Each entry names where a field comes from: a property of the contact as the API gives it, a dotted path
 * into one (`MembershipLevel.Id`), or else one of its field values, by field name or by system code. A
 * list of them is joined with spaces; `equals` makes a yes or no of whether the value is that text;
 * `falseValues`, given beside `equals`, lists the texts that are a confirmed no, each exactly as the
 * account gives it: the import still reads any value but `equals` as no, while the write of the roll puts
 * a contact in force only where the `renewsAutomatically` entry names them and the contact's value is one
 * of them (MIG-14, MIG-16), and the operator confirms them on the account (migrationPlan.md step 4.10);
 * `values` turns the account's values into the import's, and a value it does not name into none; where
 * the import's field takes a value of one of its catalogues, each value it turns into must be one the
 * catalogue holds, or the map is refused, naming it ({@see held()}); no entry reads into the contact's
 * own list of fields ({@see RAW_FIELDS}), by a path or whole, since a field is named by its name or its
 * system code and no other way;
 * `matches` gives the value only where the whole of it has the shape stated, and a value of any other
 * shape is not given. A day is taken as its date alone. `people` must say where the name comes from, and
 * `memberships`, where it is given, where the plan does; a contact with no value there holds no
 * membership. `householdRef` is the bundle a contact is in, which is a household here, and
 * `householdPayer` whether the contact is its coordinator, who pays for it (D194); a contact in no bundle
 * is in no household. `subscriptionReference` is the payment company's id for a subscription the company
 * runs itself for the contact's membership, which the account keeps in a field of the contact, and
 * `subscriptionPayerEmail` the payer's email address there (MIG-33, MIG-36); the fields' names are the
 * map's to say, as every other field's are. `groups` names the one place a contact's member groups are
 * listed, which the vendor gives as the system field `Group participation` (system code `Groups`), a list
 * of the groups the contact is in, each with its `Id` and its `Label`: each group's id is given, in the
 * order listed, as `groups.<n>`. The account gives no day a contact joined a group, so none is given.
 * `accessCard` and `secondAccessCard` name the fields that hold the numbers of the first and the second
 * access card a contact carries (ACC-6), which are the contact's secret: each is read from one place alone,
 * as it is, and no other entry may read that place, so the number goes nowhere but to the card.
 * `signatures` names, for each agreement here by its id, the one field that says the contact signed it:
 * a yes or no field that is yes, a text that `equals` makes yes, or a field that holds a day, which is
 * given as the day it was signed. Each is given, in the map's order, as `signatures.<n>` with the
 * agreement's id, and its day as `signatures.<n>.signedOn`; a field that is no, empty or any other text
 * gives none. Which agreement a field stands for is the organization's to say, and is never in the code.
 *
 * The account gives a membership record for every contact that carries a level, and says whether it is
 * switched on: the source counts a membership as held only while it is (`inForce`). A contact whose
 * membership is switched off is paid for by nobody, so where the map reads both, its bundle is given as
 * empty and it is in no household. The account gives no first day of a membership's present term:
 * `Member since` is the first day the person ever became a member, given as `memberSince` and never as a
 * span's first day, so the map takes no `startsOn`; nor does it take a line's term, since no day is read
 * out of a line's words.
 *
 * `invoices`, `invoiceLines` and `payments`, where given, say the same of an invoice, of each of its
 * lines (`OrderDetails`) and of a payment, by their documented properties ({@see INVOICE_PROPERTIES},
 * {@see INVOICE_LINE_PROPERTIES}, {@see PAYMENT_PROPERTIES}). An amount is taken from the account's whole
 * units with two decimals into minor units; the taxes on a line are read from its documented `Taxes` and
 * need no entry; the day an invoice was voided is read from its documented `VoidedDate` and needs no
 * entry either; the invoices a payment pays are its allocations, each with the amount allocated to it,
 * and an allocation to a refund pays no invoice: it gives the refund's id, what the refund took of this
 * payment and the refund's day, with no entry and no call of its own (R498); a payment's type says which
 * are donations'. An invoice
 * needs its payer and its lines' words and amounts, and a payment its payer, amount, day and way of
 * paying.
 *
 * A card's last digits are read by this plugin's code and never by a pattern in the map: only for a
 * payment made through a payment company, and only out of a text of the one shape the account writes,
 * a word of letters, `card` or `Card`, `ending with *` and four digits ({@see CARD_TEXT}). The four digits
 * are given and nothing else of that text, anywhere: a value of any other shape gives none, four bare
 * digits included, since the account keeps a check's number in the same place, and the payment still
 * comes. So the place they are read from is read by that entry alone. An admin's own note at the
 * account is not shown to the person it is about, while a note here is read by its payer, so the map
 * reads none of them ({@see ADMIN_NOTES}); a payment's public comment, which its payer could already
 * read, is its note.
 *
 * A field a contact does not carry at all is left out of its record, so the import reads it as not
 * given and never as empty: a last paid day that is not given writes no span. A name that is neither one
 * of the contact's documented properties ({@see PROPERTIES}) nor one of the account's fields is a mistake
 * in the map, which {@see unknownNames()} finds against the account's list of contact fields, and the
 * source then reads nothing.
 */
final readonly class FieldMap
{
    /** The import's fields that are days, taken as `Y-m-d`. */
    private const array DAYS = [ImportFields::DATE_OF_BIRTH, ImportFields::HOUSEHOLD_SINCE, ImportFields::MEMBER_SINCE, ImportFields::PAID_THROUGH, ImportFields::RAISED_ON, ImportFields::DUE_ON, ImportFields::RECEIVED_ON];

    /** The import's fields that are amounts, which the account writes in whole units with a fraction and the import takes in minor units. */
    private const array AMOUNTS = [ImportFields::PAID_AMOUNT, ImportFields::TOTAL, ImportFields::AMOUNT, ImportFields::REFUNDED_AMOUNT, ImportFields::LINE_AMOUNT];

    /**
     * The one shape a card's last digits are read from: a word of letters naming the card's network,
     * `card` or `Card`, `ending with *` and four digits, and the end, as the account writes them on a
     * payment made through a payment company.
     */
    public const string CARD_TEXT = '/^[A-Za-z]+ [Cc]ard ending with \\*(\\d{4})\\z/';

    /**
     * The places, by section, that hold an admin's own note at the account, which the map never reads: a
     * contact's notes, an invoice's memo, a payment's comment.
     */
    public const array ADMIN_NOTES = ['people' => ['Notes', 'Note'], 'memberships' => ['Notes', 'Note'], 'invoices' => ['Memo'], 'payments' => ['Comment']];

    /**
     * The property that holds a contact's own list of fields. No entry reads into it: a field is named by
     * its name or its system code alone, so a field read by its place in the list cannot pass the checks
     * made on what an entry names, the access cards' among them.
     */
    public const string RAW_FIELDS = 'FieldValues';

    /** The import's fields this account has no source for, by section, with why. */
    private const array NO_SOURCE = [
        'memberships' => [ImportFields::STARTS_ON => 'The account gives no first day of a membership\'s present term: its first day joined is memberSince.'],
        'invoiceLines' => [
            ImportFields::LINE_STARTS_ON => 'The account gives no day of a line\'s term, and none is read out of its words.',
            ImportFields::LINE_ENDS_ON => 'The account gives no day of a line\'s term, and none is read out of its words.',
        ],
    ];

    /** How many minor units make one of the account's units: its amounts are written with two decimals. */
    public const int MINOR_UNITS = 100;

    /** The properties the vendor documents on an invoice. */
    public const array INVOICE_PROPERTIES = ['Id', 'Url', 'Value', 'DocumentDate', 'Contact', 'CreatedDate', 'CreatedBy', 'UpdatedDate', 'UpdatedBy', 'DocumentNumber', 'IsPaid', 'PaidAmount', 'OrderType', 'EventRegistration', 'OrderDetails', 'Memo', 'PublicMemo', 'VoidedDate'];

    /** The properties the account gives on a line of an invoice, which only an invoice read by its id carries. */
    public const array INVOICE_LINE_PROPERTIES = ['Value', 'OrderDetailType', 'Notes', 'Qty', 'Taxes'];

    /** The properties the account gives on a payment, in its list and by its id. */
    public const array PAYMENT_PROPERTIES = ['Id', 'Url', 'Value', 'DocumentDate', 'Contact', 'CreatedDate', 'CreatedBy', 'UpdatedDate', 'UpdatedBy', 'Tender', 'Comment', 'PublicComment', 'AllocatedValue', 'RefundedAmount', 'Type', 'Donation', 'PaymentMethodID', 'PaymentOrigin', 'PaymentProgress'];

    /** The properties the account gives on a contact, beside its field values; some only on a contact that carries a level. */
    public const array PROPERTIES = ['Id', 'Url', 'FirstName', 'LastName', 'Organization', 'Email', 'DisplayName', 'ProfileLastUpdated', 'MembershipLevel', 'MembershipEnabled', 'MemberRenewalType', 'Status', 'IsAccountAdministrator', 'TermsOfUseAccepted', 'FieldValues'];

    /**
     * @param  array<string, FieldSource>  $people  Where each field of a person comes from.
     * @param  array<string, FieldSource>  $memberships  Where each field of a membership comes from; empty when the map reads none.
     * @param  array<string, FieldSource>  $invoices  Where each field of an invoice comes from in the invoice; empty when the map reads none.
     * @param  array<string, FieldSource>  $invoiceLines  Where each field of a line comes from in each of the invoice's lines.
     * @param  array<string, FieldSource>  $payments  Where each field of a payment comes from in the payment; empty when the map reads none.
     * @param  ?FieldSource  $groups  Where the list of the member groups a contact is in comes from; null when the map reads none.
     * @param  array<string, FieldSource>  $signatures  Where it is said that a contact signed each agreement here, by the agreement's id; empty when the map reads none.
     */
    public function __construct(
        public array $people,
        public array $memberships,
        public array $invoices = [],
        public array $invoiceLines = [],
        public array $payments = [],
        public ?FieldSource $groups = null,
        public array $signatures = [],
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
        $signatures = is_array($data['people'] ?? null) ? self::signaturesOf($data['people'][ImportFields::SIGNATURES] ?? null) : [];
        if (is_string($signatures)) {
            return $signatures;
        }
        if (is_array($data['people'] ?? null)) {
            unset($data['people'][ImportFields::SIGNATURES]);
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
        $groups = $people[ImportFields::GROUPS] ?? null;
        unset($people[ImportFields::GROUPS]);
        if ($groups !== null && (count($groups->paths) !== 1 || $groups->equals !== null || $groups->values !== null || $groups->matches !== null)) {
            return 'The field map\'s people says where groups comes from as one place alone: the list of the member groups a contact is in.';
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
        $card = $payments[ImportFields::CARD_LAST_DIGITS] ?? null;
        if ($card !== null && (count($card->paths) !== 1 || $card->equals !== null || $card->values !== null || $card->matches !== null)) {
            return 'The field map\'s payments says where cardLastDigits comes from as one place alone: the plugin reads the digits out of it.';
        }
        foreach ($payments as $name => $source) {
            if ($card !== null && $name !== ImportFields::CARD_LAST_DIGITS && array_intersect($source->paths, $card->paths) !== []) {
                return "The field map's payments reads where a card's digits are written for {$name}: nothing of that text but the four digits is taken.";
            }
        }
        $accessCards = self::accessCardsRead($people, ['people' => [...$people, ...($groups === null ? [] : [ImportFields::GROUPS => $groups]), ...self::signatureEntries($signatures)], 'memberships' => $memberships, 'invoices' => $invoices, 'invoiceLines' => $invoiceLines, 'payments' => $payments]);
        if ($accessCards !== null) {
            return $accessCards;
        }

        return new self($people, $memberships, $invoices, $invoiceLines, $payments, $groups, $signatures);
    }

    /**
     * A contact's fields as a person, by the import's names, with the id of each member group it is in.
     *
     * @param  array<array-key, mixed>  $contact  The contact as the API gives it.
     * @return array<string, string|int|bool|null>
     */
    public function person(array $contact): array
    {
        $fields = self::fieldsOf($this->people, $contact);
        if (array_key_exists(ImportFields::HOUSEHOLD_REFERENCE, $this->people) && ($this->membership($contact)[ImportFields::IN_FORCE] ?? null) === false) {
            // A membership switched off is paid for by nobody: its bundle is given as empty, so the person is in no household.
            unset($fields[ImportFields::HOUSEHOLD_PAYER], $fields[ImportFields::HOUSEHOLD_SINCE]);
            $fields[ImportFields::HOUSEHOLD_REFERENCE] = null;
        }
        $signed = 0;
        foreach ($this->signatures as $agreementId => $source) {
            $value = $source->carriedBy($contact) ? $source->valueIn($contact) : null;
            $day = is_string($value) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $found) === 1 ? $found[1] : null;
            if (($value === true || $day !== null) && $signed < ImportFields::MOST_ITEMS) {
                $fields[ImportFields::signatureField($signed)] = (string) $agreementId;
                if ($day !== null) {
                    $fields[ImportFields::signatureDayField($signed)] = $day;
                }
                $signed++;
            }
        }
        $index = 0;
        foreach ($this->groups?->listIn($contact) ?? [] as $group) {
            $id = $group['Id'] ?? null;
            if ((is_int($id) || (is_string($id) && preg_match('/^\d{1,18}$/', $id) === 1)) && $index < ImportFields::MOST_ITEMS) {
                $fields[ImportFields::groupField($index)] = (string) $id;
                $index++;
            }
        }

        return $fields;
    }

    /**
     * A contact's fields as a membership, by the import's names, whether or not the membership is switched
     * on, which `inForce` says where the map reads it; null when the map reads no memberships or the
     * contact carries no level.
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
     * @param  array<array-key, mixed>  $invoice  The invoice as the API gives it: from its list, with no lines, or by its id.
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
        // The account's list carries no lines: only an invoice read by its id has them.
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
     * reads no payments. A card's last digits are given only for a payment made through a payment company,
     * and only out of a text of the one shape {@see CARD_TEXT}: the account keeps a check's number in the
     * same place. An allocation to a refund pays no invoice: it gives that refund's id, what it gave back of
     * this payment, its `Value`, in minor units, and the day of its `RefundDate`, in the
     * order the account lists them, so a refund split over two payments is given on each with its own share.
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
        // The whole text as the account gives it, untrimmed, is held to the shape.
        $text = isset($fields[ImportFields::CARD_LAST_DIGITS]) ? $this->payments[ImportFields::CARD_LAST_DIGITS]->textIn($payment) : null;
        unset($fields[ImportFields::CARD_LAST_DIGITS]);
        if (($fields[ImportFields::PAYMENT_METHOD] ?? null) === LedgerPaymentMethod::Plugin->value && is_string($text) && preg_match(self::CARD_TEXT, $text, $card) === 1) {
            $fields[ImportFields::CARD_LAST_DIGITS] = $card[1];
        }
        $index = 0;
        $refunds = 0;
        foreach ($allocations as $allocation) {
            $value = $allocation['Value'] ?? null;
            $amount = is_int($value) || is_float($value) ? (int) round($value * self::MINOR_UNITS) : null;
            $invoice = is_array($allocation['Invoice'] ?? null) ? ($allocation['Invoice']['Id'] ?? null) : null;
            if (is_int($invoice) && $index < ImportFields::MOST_ITEMS) {
                $fields[ImportFields::paysField($index)] = (string) $invoice;
                $fields[ImportFields::paysAmountField($index)] = $amount;
                $index++;
            }
            $refund = is_array($allocation['Refund'] ?? null) ? ($allocation['Refund']['Id'] ?? null) : null;
            $day = $allocation['RefundDate'] ?? null;
            if (is_int($refund) && $refunds < ImportFields::MOST_ITEMS) {
                $fields[ImportFields::refundField($refunds, ImportFields::REFUND_ID)] = (string) $refund;
                $fields[ImportFields::refundField($refunds, ImportFields::REFUND_AMOUNT)] = $amount;
                $fields[ImportFields::refundField($refunds, ImportFields::REFUND_GIVEN_BACK_ON)] = is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}/', $day) === 1 ? substr($day, 0, 10) : null;
                $refunds++;
            }
        }

        return $fields;
    }

    /**
     * Whether the map reads the member groups a contact is in.
     */
    public function readsGroups(): bool
    {
        return $this->groups !== null;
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
     * The names the map's sections of invoices, their lines and payments read that are no property the
     * account gives on what each reads, by the first step of a dotted path.
     *
     * @return list<string>
     */
    public function unknownDocumentNames(): array
    {
        $unknown = [];
        $sections = [[$this->invoices, self::INVOICE_PROPERTIES], [$this->invoiceLines, self::INVOICE_LINE_PROPERTIES], [$this->payments, self::PAYMENT_PROPERTIES]];
        foreach ($sections as [$sources, $properties]) {
            foreach ($sources as $source) {
                foreach ($source->paths as $path) {
                    if (! in_array(explode('.', $path)[0], $properties, true)) {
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
        foreach ([...array_values($this->people), ...array_values($this->memberships), ...($this->groups === null ? [] : [$this->groups]), ...array_values($this->signatures)] as $source) {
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
     * The names the map's people and memberships read that are an admin's own note, by the field's name or
     * by its system code.
     *
     * @param  array<string, string>  $fieldNames  The name of each of the account's fields, by its name and by its system code.
     * @return list<string>
     */
    public function adminNotesRead(array $fieldNames): array
    {
        $read = [];
        foreach ([...array_values($this->people), ...array_values($this->memberships), ...($this->groups === null ? [] : [$this->groups]), ...array_values($this->signatures)] as $source) {
            foreach ($source->paths as $path) {
                if (in_array($fieldNames[$path] ?? $path, self::ADMIN_NOTES['people'], true)) {
                    $read[] = $path;
                }
            }
        }

        return array_values(array_unique($read));
    }

    /**
     * What is wrong with where the map reads an access card's number, or null: each card's entry reads one
     * place alone and takes its value as it is, and no other entry of any section reads that place, so a
     * card's number is given as nothing but the card. The words name the entry, never a value.
     *
     * @param  array<string, FieldSource>  $people  The entries of people.
     * @param  array<string, array<string, FieldSource>>  $sections  Every section's entries, by its name.
     */
    private static function accessCardsRead(array $people, array $sections): ?string
    {
        foreach (ImportFields::ACCESS_CARDS as $cardField) {
            $card = $people[$cardField] ?? null;
            if ($card === null) {
                continue;
            }
            if (count($card->paths) !== 1 || $card->equals !== null || $card->values !== null || $card->matches !== null) {
                return "The field map's people says where {$cardField} comes from as one place alone, taken as it is: the plugin reads the card's number out of it and nothing else.";
            }
            foreach ($sections as $section => $sources) {
                foreach ($sources as $name => $source) {
                    if (($section !== 'people' || $name !== $cardField) && array_intersect($source->paths, $card->paths) !== []) {
                        return "The field map's {$section} reads where an access card's number is written for {$name}: nothing is read from that place but the card.";
                    }
                }
            }
        }

        return null;
    }

    /**
     * The entries that reach the field an access card's number is in by another name for it, held against
     * the account's own fields: a field is found by its name or by its system code, so each name the map
     * reads is taken to the field it truly is. Each is given as `<section> <entry>`, never with a value;
     * empty where none does.
     *
     * @param  array<string, string>  $fieldNames  The name of each of the account's fields, by its name and by its system code.
     * @return list<string>
     */
    public function accessCardFieldsReadElsewhere(array $fieldNames): array
    {
        $field = static fn (string $path): string => $fieldNames[$path] ?? $path;
        $sections = ['people' => [...$this->people, ...($this->groups === null ? [] : [ImportFields::GROUPS => $this->groups]), ...self::signatureEntries($this->signatures)], 'memberships' => $this->memberships, 'invoices' => $this->invoices, 'invoiceLines' => $this->invoiceLines, 'payments' => $this->payments];
        $found = [];
        foreach (ImportFields::ACCESS_CARDS as $cardField) {
            $card = $this->people[$cardField] ?? null;
            if ($card === null) {
                continue;
            }
            $cardPlaces = array_map($field, $card->paths);
            foreach ($sections as $section => $sources) {
                foreach ($sources as $name => $source) {
                    if (($section !== 'people' || $name !== $cardField) && array_intersect(array_map($field, $source->paths), $cardPlaces) !== []) {
                        $found[] = "{$section} {$name}";
                    }
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Where the map says a contact signed each agreement here, or what is wrong with it: an object of the
     * agreement's id here to one field, taken as it is or made a yes or no by `equals`. No entry reads
     * into the contact's own list of fields, nor an admin's own note.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  The entry as decoded; null where the map has none.
     * @return array<string, FieldSource>|string By the agreement's id.
     */
    private static function signaturesOf(mixed $value): array|string
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || $value === [] || array_is_list($value)) {
            return 'The field map\'s people says where signatures come from as an object of each agreement\'s id here to the field that says a contact signed it.';
        }
        $sources = [];
        foreach ($value as $agreementId => $entry) {
            $agreementId = (string) $agreementId;
            $source = FieldSource::read($entry);
            if (trim($agreementId) === '' || strlen($agreementId) > 64 || $source === null || count($source->paths) !== 1 || $source->values !== null || $source->matches !== null) {
                return "The field map's people says where the signature of {$agreementId} comes from in a way it cannot read: one field, taken as it is or with equals.";
            }
            $path = $source->paths[0];
            if ($path === self::RAW_FIELDS || str_starts_with($path, self::RAW_FIELDS.'.')) {
                return "The field map's people reads the signature of {$agreementId} from inside ".self::RAW_FIELDS.', the contact\'s own list of fields: a field is named by its name or its system code, and no other way.';
            }
            if (in_array($path, self::ADMIN_NOTES['people'], true)) {
                return "The field map's people reads {$path} for the signature of {$agreementId}, which is an admin's own note at the account and is never shown to the person it is about, so it is never read.";
            }
            $sources[$agreementId] = $source;
        }

        return $sources;
    }

    /**
     * The entries of signatures, each named as the checks of every section name one.
     *
     * @param  array<string, FieldSource>  $signatures  By the agreement's id.
     * @return array<string, FieldSource>
     */
    private static function signatureEntries(array $signatures): array
    {
        $entries = [];
        foreach ($signatures as $agreementId => $source) {
            $entries[ImportFields::SIGNATURES.' '.$agreementId] = $source;
        }

        return $entries;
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
            $none = self::NO_SOURCE[$section][$name] ?? null;
            if ($none !== null) {
                return "The field map's {$section} names {$name}, which this account has no source for. {$none}";
            }
            $source = FieldSource::read($entry);
            if ($source === null) {
                return "The field map's {$section} says where {$name} comes from in a way it cannot read.";
            }
            foreach ($source->paths as $path) {
                if ($path === self::RAW_FIELDS || str_starts_with($path, self::RAW_FIELDS.'.')) {
                    return "The field map's {$section} reads {$name} from inside ".self::RAW_FIELDS.', the contact\'s own list of fields: a field is named by its name or its system code, and no other way.';
                }
            }
            $notes = array_intersect($source->paths, self::ADMIN_NOTES[$section] ?? []);
            if ($notes !== []) {
                return "The field map's {$section} reads ".implode(', ', $notes)." for {$name}, which is an admin's own note at the account and is never shown to the person it is about, so it is never read.";
            }
            $held = self::held($name);
            if ($held !== null) {
                foreach ($source->values ?? [] as $theirs => $ours) {
                    if (! in_array($ours, $held, true)) {
                        return "The field map's {$section} turns {$theirs} into the {$name} {$ours}, which the import does not know: it knows ".implode(', ', $held).'.';
                    }
                }
            }
            $sources[$name] = $source;
        }

        return $sources;
    }

    /**
     * The values the import holds for one of its fields that takes a value of one of its catalogues; null
     * for a field that takes any. A value the map turns an account's value into for such a field must be
     * one of them, so a value the catalogue no longer holds, such as one a rename changed, refuses the map
     * by name before a run reads anything, and never makes every record a problem one at a time.
     *
     * @param  string  $name  The import's field.
     * @return ?list<string>
     */
    private static function held(string $name): ?array
    {
        $cases = match ($name) {
            ImportFields::STATUS => MembershipStatus::cases(),
            ImportFields::INVOICE_TYPE => LedgerInvoiceType::cases(),
            ImportFields::LINE_TYPE => InvoiceLineType::cases(),
            ImportFields::PAYMENT_METHOD => LedgerPaymentMethod::cases(),
            default => null,
        };

        return $cases === null ? null : array_map(static fn (\BackedEnum $case): string => (string) $case->value, $cases);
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
            if (! $source->carriedBy($contact) || $source->withheldIn($contact)) {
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
