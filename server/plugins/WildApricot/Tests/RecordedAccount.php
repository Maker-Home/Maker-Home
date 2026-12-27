<?php

declare(strict_types=1);

namespace Plugins\WildApricot\Tests;

use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Promise\Create;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Plugins\WildApricot\AccountApi;

/**
 * The account's API faked in Laravel's HTTP client, answering in the shapes a read of a real account
 * found, with sample values only.
 *
 * Beside each shape is what it stands on: the account's own answers, or the vendor's description of its
 * API where the account was not asked.
 * - The token address answers a token for the key it holds, with the account's number and its view
 *   scopes (the account's answers).
 * - The account itself answers its time zone, as an offset from universal time in minutes, and its
 *   currency, by its code (the vendor's description).
 * - The list of membership levels answers its count with `$count`, and otherwise the levels paged by
 *   `$skip` and `$top`, at most a hundred a page, each with its fee, its type, its bundle limit and its
 *   renewal period (the vendor's description).
 * - The list of contact fields gives each field's name, system code and type (`FieldType`) (the vendor's
 *   description; the names and codes are the account's).
 * - The list of member groups gives each group's id, address, name and description, as one list (the
 *   vendor's description); a contact's `Group participation` (system code `Groups`) lists the groups it is
 *   in, each with its `Id` and its name as `Label`, and gives no day it joined (the vendor's forum, to
 *   confirm against the account).
 * - The list of contacts answers synchronously only with `$async=false`, and otherwise later (the
 *   account's answers): with `idsOnly` every contact's id, archived ones included, in no order; with
 *   `$count` the count; both of the contacts whose `ProfileLastUpdated` falls on or after a day with the
 *   filter `'Profile last updated' ge <day>`; with a filter `Id in [...]` the contacts of those ids, at most
 *   `$top`, under `Contacts`. Any other read of the list, which the plugin does not make, is refused.
 * - A contact that never had a level carries none of the fields of a member ({@see MEMBER_FIELDS}) and
 *   none of the properties `MembershipLevel`, `Status`, `MembershipEnabled` and `MemberRenewalType`; a
 *   contact whose membership is switched off keeps its level and its status; `Member role` is plain text;
 *   `Bundle ID` is a number; `ProfileLastUpdated` and `Member since` carry an offset and no fraction of a
 *   second, and `Renewal due` carries no offset (the account's answers).
 * - The lists of invoices and of payments are paged by `$skip` and `$top`, at most 100 a call, newest
 *   first by their date, under `Invoices` and `Payments`, of one contact with `contactId`, and of those
 *   dated on or after a day with `StartDate`, counted the same way; they carry no
 *   invoice's lines; a voided invoice is listed only with `includeVoided`; `$count` counts every
 *   document, voided invoices included whether asked for or not (the account's answers).
 * - With `idsOnly` the invoices' list gives the id of every invoice that is not voided, whatever
 *   `includeVoided` says, and the payments' list gives a hundred ids a call, paged as the list is (the
 *   account's answers). The plugin reads neither.
 * - An invoice read by its id carries its lines (`OrderDetails`), each with `Value`, `OrderDetailType`,
 *   `Notes`, `Qty` and `Taxes`; a document's date ends in `+00:00` while its moments made and changed
 *   carry no offset; a voided invoice carries `VoidedDate`, and one that is not, none (the account's
 *   answers).
 * - A payment carries `Donation` as an id and an address or null, `PaymentOrigin`, `PaymentProgress`,
 *   `RefundedAmount`, and `PaymentMethodID` empty or, on a payment by card, the card's network and last
 *   four digits as one line of text; `PublicComment` only when one was written (the account's answers).
 * - A payment's allocations are a list, each with `InvoiceDate`, `InvoiceNumber`, `PaymentDate` and
 *   `PaymentType`, and one that gave money back is to a refund, with `Refund` and `RefundDate` and no
 *   invoice; a payment allocated to nothing, or a donation's, has none (the account's answers).
 * - The list of events answers synchronously only with `$async=false`, and otherwise later; it is
 *   paged by `$skip` and `$top`, at most 100 a call, under `Events`, past events as well as coming ones,
 *   and counted with `$count`. An item of the list has `AccessLevel`, `CheckedInAttendeesNumber`,
 *   `ConfirmedRegistrationsCount`, `EndDate`, `EndTimeSpecified`, `EventOrganizers`, `EventType`,
 *   `HasEnabledRegistrationTypes`, `Id`, `Location`, `Name`, `PendingRegistrationsCount`,
 *   `RegistrationEnabled`, `RegistrationsLimit`, `StartDate`, `StartTimeSpecified`, `Tags`, `Url` and
 *   `WaitListRegistrationCount` and no others, so neither `Details` nor `Sessions` (the account's
 *   answers). An event's moments carry their own offset, which follows daylight time, while the account's
 *   `UtcOffset` is one number all year (the account's answers). An event read by its id carries, besides,
 *   `Sessions` and `Details` with `DescriptionHtml`, `TimeZone` and `RegistrationTypes`, each type with
 *   `Id`, `IsEnabled`, `BasePrice`, `Availability`, `RegistrationCode`, `AvailableForMembershipLevels` and
 *   `MaximumRegistrantsCount` (the vendor's description).
 * - The list of an event's registrations (`eventregistrations?eventId=`) is one list, not paged, counted
 *   with `$count`, which answers `Count` and equals the list's rows; with `includeWaitlist=false` both
 *   leave the waiting list out. A row has `CheckInStatusChangeDate`, `CheckInStatusChangedBy`, `Contact`,
 *   `DisplayName`, `Event`, `Id`, `IsCheckedIn`, `IsGuestRegistration`, `IsPaid`, `Memo`, `OnWaitlist`,
 *   `Organization`, `PaidSum`, `RegistrationDate`, `RegistrationFee`, `RegistrationFields`,
 *   `RegistrationType`, `RegistrationTypeId`, `ShowToPublic`, `Status` and `Url`, and asked with
 *   `includeDetails=true` also `GuestRegistrationsSummary`, with `GuestRegistrations`, `NumberOfGuests`
 *   and `NumberOfGuestsCheckedIn`, and `Invoice`; the statuses seen are `Free` and `Paid` (the account's
 *   answers). A canceled one's `Status` `Canceled`, a guest's own row and its `ParentRegistration` are the
 *   vendor's description, not seen from the account.
 *
 * - A second key, of an application with full access, is exchanged for a token of its own, which writes
 *   and reads nothing; the token of the key that reads is refused a write, as an application with the
 *   read-only access setting is (the vendor's description, article 180).
 * - One contact is read by its id, and the list of contacts is filtered by an email address
 *   (`Email eq '...'`) (the vendor's description, articles 502 and 2911).
 * - A contact is updated with what the body carries alone (`PUT /contacts/{id}`): whether its membership is
 *   switched on, its status and its field values by name; and a contact is made (`POST /contacts`) with its
 *   email address, names, level and whether its membership is switched on; each answers the contact (the
 *   vendor's description; what the account then does of its own is to confirm, and is not played).
 */
final class RecordedAccount
{
    /** The key the account takes. */
    public const string KEY = 'recorded-api-key';

    /** The key of the second application, with full access, that writes. */
    public const string WRITE_KEY = 'recorded-write-key';

    /** The first id a contact made through the API is given. */
    public const int FIRST_MADE_ID = 900_001;

    /** Every field an item of the list of events has, and no other. */
    private const array EVENT_LISTED = [
        'AccessLevel', 'CheckedInAttendeesNumber', 'ConfirmedRegistrationsCount', 'EndDate', 'EndTimeSpecified', 'EventOrganizers', 'EventType',
        'HasEnabledRegistrationTypes', 'Id', 'Location', 'Name', 'PendingRegistrationsCount', 'RegistrationEnabled', 'RegistrationsLimit',
        'StartDate', 'StartTimeSpecified', 'Tags', 'Url', 'WaitListRegistrationCount',
    ];

    /** The code that opens a host's ticket, in every recorded event. */
    public const string REGISTRATION_CODE = 'sample-code-4417';

    /** The words of every recorded registration's memo, and of its answer to the registration form. */
    public const string REGISTRATION_WORDS = 'sample-form-answer-6203';

    /** The account's number. */
    public const int ACCOUNT_ID = 412233;

    /** The life of a token, in seconds (the account's answers). */
    public const int TOKEN_SECONDS = 1800;

    /** The account's offset from universal time, in minutes, a sample of the shape the vendor describes. */
    public const int UTC_OFFSET_MINUTES = -300;

    /** The most a page of a list holds, and the most ids the payments' list of ids gives at a time (the account's answers). */
    public const int LIST_PAGE = 100;

    /** The account's contact fields the tests read, each name with its system code (the account's answers). */
    public const array FIELDS = [
        'First name' => 'FirstName',
        'Last name' => 'LastName',
        'Email' => 'Email',
        'Phone' => 'Phone',
        'Notes' => 'Notes',
        'Membership level ID' => 'MembershipLevelId',
        'Membership enabled' => 'MembershipEnabled',
        'Renewal type' => 'MemberRenewalType',
        'Member role' => 'MemberRole',
        'Member since' => 'MemberSince',
        'Renewal due' => 'RenewalDue',
        'Bundle ID' => 'BundleId',
        'Level last changed' => 'LevelLastChanged',
        'slackid' => 'custom-30000001',
        'Note' => 'custom-30000002',
        'Paypal Subscription ID' => 'custom-30000003',
        'Paypal Email' => 'custom-30000004',
        'Group participation' => 'Groups',
    ];

    /** The fields a contact that never had a level does not carry at all (the account's answers). */
    public const array MEMBER_FIELDS = ['Membership level ID', 'Membership enabled', 'Renewal type', 'Member role', 'Member since', 'Renewal due', 'Bundle ID', 'Level last changed', 'slackid', 'Note', 'Paypal Subscription ID', 'Paypal Email'];

    /** The HTTP client, faked. */
    public readonly Factory $http;

    /** @var list<array<string, mixed>> The contacts, in the order they were added. */
    private array $contacts = [];

    /** @var array<int, array<string, mixed>> The invoices, by id, each with its lines. */
    private array $invoices = [];

    /** @var list<array<string, mixed>> The member groups, in the order the account lists them. */
    private array $groups = [];

    /** @var list<array<string, mixed>> The membership levels, in the order the account lists them. */
    private array $levels = [];

    /** The most levels a page of their list gives, as the vendor documents `$top`. */
    public const int LEVEL_PAGE = 100;

    /** @var array<int, array<string, mixed>> The payments, by id. */
    private array $payments = [];

    /** @var array<int, list<array<string, mixed>>> What each payment was allocated to, by the payment's id. */
    private array $allocations = [];

    /** @var array<int, array<string, mixed>> The events, by id, each as it is read by its id. */
    private array $events = [];

    /** @var array<int, list<array<string, mixed>>> The registrations of each event, by the event's id, with their form's answers. */
    private array $registrations = [];

    /** @var list<string> The account's contact fields beyond {@see FIELDS}, by name, each listed with no system code. */
    public array $uncodedFields = [];

    /** How many tokens it issued. */
    public int $tokensIssued = 0;

    /** How many tokens it issued for the key that writes. */
    public int $writeTokensIssued = 0;

    /** @var ?int A status every update and every making of a contact is answered with, writing nothing; null to write. */
    public ?int $writeStatus = null;

    /** Whether every request is answered that the service is unavailable, as an account that cannot be reached. */
    public bool $unreachable = false;

    /** @var ?int A status every list of contacts is answered with in place of the list. */
    public ?int $contactsStatus = null;

    /** @var ?string A body every list of contacts is answered with in place of the list. */
    public ?string $contactsBody = null;

    /** @var ?\Closure(Request): void What happens on the account before each request is answered, as on a live account; null for nothing. */
    public ?\Closure $beforeAnswer = null;

    /** @var ?\Closure(Request, float): bool Whether a request, given its seconds, is not answered in time; null for none. */
    public ?\Closure $timesOut = null;

    /** @var list<float> The seconds each request was given, in order. */
    public array $secondsGiven = [];

    /**
     * Fake the client.
     */
    public function __construct()
    {
        $this->http = new Factory;
        $this->http->fake(function (Request $request, array $options): mixed {
            $seconds = $options['timeout'] ?? null;
            $this->secondsGiven[] = is_int($seconds) || is_float($seconds) ? (float) $seconds : -1.0;
            if ($this->timesOut !== null && ($this->timesOut)($request, end($this->secondsGiven))) {
                return Create::rejectionFor(new NetworkTimeoutException('cURL error 28: Operation timed out', $request->toPsrRequest()));
            }

            return $this->respond($request);
        });
    }

    /**
     * A contact as the account gives one: its id, its names and email as shortcuts, when its profile last
     * changed, its level, status, whether its membership is switched on and how it renews where it carries
     * a level, and its field values; a contact that never had a level carries no field of a member.
     *
     * @param  int  $id  Its id.
     * @param  string  $firstName  Its first name.
     * @param  \DateTimeImmutable  $changedAt  When its profile last changed.
     * @param  ?int  $levelId  Its membership level's id; null for a contact that never had one.
     * @param  array<string, string|int|bool|null|array<string, int|string>|list<array<string, int|string>>>  $fields  Its field values, by field name, over the empty ones.
     * @param  bool  $enabled  Whether its membership is switched on, where it carries a level.
     * @param  string  $renewal  How its membership renews, `Automatic` or `Manual`, where it carries a level.
     * @param  string  $status  Its membership's status, where it carries a level.
     * @return array<string, mixed>
     */
    public static function contact(int $id, string $firstName, \DateTimeImmutable $changedAt, ?int $levelId = null, array $fields = [], bool $enabled = true, string $renewal = 'Manual', string $status = 'Active'): array
    {
        $given = [
            'First name' => $firstName,
            'Last name' => 'Sample',
            'Email' => "contact-{$id}@example.org",
            'Phone' => '',
            'Notes' => '',
        ];
        if ($levelId !== null) {
            $given = [...$given, 'Membership level ID' => $levelId, 'Membership enabled' => $enabled, 'Renewal type' => $renewal];
        }
        $values = [];
        foreach ([...array_fill_keys(array_keys(self::FIELDS), null), ...$given, ...$fields] as $name => $value) {
            if ($levelId === null && in_array($name, self::MEMBER_FIELDS, true) && ! array_key_exists($name, $fields)) {
                continue;
            }
            $values[] = ['FieldName' => (string) $name, 'Value' => $value, 'SystemCode' => self::FIELDS[$name] ?? 'custom-'.crc32((string) $name)];
        }
        $zone = new \DateTimeZone(sprintf('-%02d:00', intdiv(-self::UTC_OFFSET_MINUTES, 60)));
        $contact = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts/'.$id,
            'FirstName' => $firstName,
            'LastName' => 'Sample',
            'Organization' => '',
            'Email' => "contact-{$id}@example.org",
            'DisplayName' => "Sample, {$firstName}",
            'ProfileLastUpdated' => $changedAt->setTimezone($zone)->format('Y-m-d\\TH:i:sP'),
            'IsAccountAdministrator' => false,
            'TermsOfUseAccepted' => true,
            'FieldValues' => $values,
        ];
        if ($levelId !== null) {
            $contact['MembershipLevel'] = ['Id' => $levelId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/membershiplevels/'.$levelId, 'Name' => 'Level '.$levelId];
            $contact['Status'] = $status;
            $contact['MembershipEnabled'] = $enabled;
            $contact['MemberRenewalType'] = $renewal;
        }

        return $contact;
    }

    /**
     * A day as the account writes `Member since`: midnight, with the account's offset.
     *
     * @param  \DateTimeImmutable  $day  The day.
     */
    public static function memberSince(\DateTimeImmutable $day): string
    {
        return $day->format('Y-m-d').sprintf('T00:00:00-%02d:00', intdiv(-self::UTC_OFFSET_MINUTES, 60));
    }

    /**
     * A day as the account writes `Renewal due`: midnight, with no offset.
     *
     * @param  \DateTimeImmutable  $day  The day.
     */
    public static function renewalDue(\DateTimeImmutable $day): string
    {
        return $day->format('Y-m-d').'T00:00:00';
    }

    /**
     * Hold contacts.
     *
     * @param  array<string, mixed>  ...$contacts  The contacts.
     */
    public function hold(array ...$contacts): void
    {
        foreach ($contacts as $contact) {
            $this->contacts[] = $contact;
        }
    }

    /**
     * Hold a member group, as the account's list of member groups gives one: its id, its address, its name
     * and its description (the vendor's description of a group in that list).
     *
     * @param  int  $id  Its id.
     * @param  string  $name  Its name.
     * @param  string  $description  Its description; empty for none.
     */
    public function holdGroup(int $id, string $name, string $description = ''): void
    {
        $this->groups[] = ['Id' => $id, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/membergroups/'.$id, 'Name' => $name, 'Description' => $description];
    }

    /**
     * Hold a membership level, as the account's list of levels gives one (the vendor's description of a
     * level): its id, its address, its name, an empty description, open to the public, individual, a fee of
     * 50 a month renewed from the day joined, with no approval, and whatever else is given in their place.
     *
     * @param  int  $id  Its id.
     * @param  string  $name  Its name.
     * @param  array<string, mixed>  $more  Its other properties, in place of those it would have.
     */
    public function holdLevel(int $id, string $name, array $more = []): void
    {
        $this->levels[] = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/membershiplevels/'.$id,
            'Name' => $name,
            'Description' => '',
            'PublicCanApply' => true,
            'Type' => 'Individual',
            'MembershipFee' => 50.0,
            'RenewalPeriod' => ['Kind' => 'Monthly', 'StartFromJoinDate' => true, 'AutomaticRecurringPayments' => false, 'ApplicationReview' => ['PrepayRequired' => false, 'AdminApprovalRequired' => false]],
            ...$more,
        ];
    }

    /**
     * The value of `Group participation` for a contact in some member groups, as the account gives it: a
     * list of the groups, each with its id and its name as `Label`.
     *
     * @param  array<int, string>  $groups  The groups' names, by id.
     * @return list<array<string, int|string>>
     */
    public static function inGroups(array $groups): array
    {
        $value = [];
        foreach ($groups as $id => $name) {
            $value[] = ['Id' => $id, 'Label' => $name];
        }

        return $value;
    }

    /**
     * Hold an invoice, as the account gives one read by its id: its id, its contact, its date, its total,
     * what was paid of it, its type and its lines, each with its quantity and its taxes where it carries
     * any. Its list gives it without its lines.
     *
     * @param  int  $id  Its id.
     * @param  int  $contactId  Its contact.
     * @param  string  $date  Its date and time, `Y-m-d\TH:i:s`, which the account writes as its date with `+00:00` and as the moment it was made with no offset.
     * @param  list<array<string, mixed>>  $lines  Its lines, as the account gives them; a quantity of 1 where one is not given.
     * @param  float  $paid  What was paid of it.
     */
    public function holdInvoice(int $id, int $contactId, string $date, array $lines, float $paid = 0.0): void
    {
        $moment = substr($date, 0, 19);
        unset($this->invoices[$id]);
        $this->invoices[$id] = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/invoices/'.$id,
            'Value' => (float) array_sum(array_map(static fn (array $line): float => (float) (is_array($line['Taxes'] ?? null) ? $line['Taxes']['Amount'] : $line['Value']), $lines)),
            'DocumentDate' => $moment.'+00:00',
            'Contact' => ['Id' => $contactId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts/'.$contactId, 'Name' => 'Sample'],
            'CreatedDate' => $moment,
            'CreatedBy' => null,
            'UpdatedDate' => $moment,
            'UpdatedBy' => null,
            'DocumentNumber' => (string) (1000 + $id),
            'IsPaid' => $paid > 0,
            'PaidAmount' => $paid,
            'OrderType' => 'MembershipRenewal',
            'OrderDetails' => array_map(static fn (array $line): array => [...$line, 'Qty' => $line['Qty'] ?? 1], $lines),
            'Memo' => '',
        ];
    }

    /**
     * Void an invoice, as the account does: it keeps the invoice, dated, and lists it only when asked to
     * include what is voided.
     *
     * @param  int  $id  Its id.
     * @param  string  $date  The moment, `Y-m-d\TH:i:s`.
     */
    public function voidInvoice(int $id, string $date): void
    {
        $this->invoices[$id]['VoidedDate'] = $date;
        $this->invoices[$id]['UpdatedDate'] = $date;
    }

    /**
     * Mark a payment changed at a moment, as the account does when it is edited.
     *
     * @param  int  $id  Its id.
     * @param  string  $date  The moment, `Y-m-d\TH:i:s`.
     */
    public function touchPayment(int $id, string $date): void
    {
        $this->payments[$id]['UpdatedDate'] = $date;
    }

    /**
     * Hold a payment, as the account gives one, with the invoices it was allocated to.
     *
     * @param  int  $id  Its id.
     * @param  int  $contactId  Its contact.
     * @param  string  $date  Its date and time, `Y-m-d\TH:i:s`.
     * @param  float  $value  Its amount.
     * @param  string  $tender  The tender's name; empty for a payment with none.
     * @param  ?string  $methodId  What the account keeps as the method's id: on a payment by card, the card's network and last four digits as one text; empty or null for none.
     * @param  array<int, float>  $allocatedTo  What it was allocated to, by the invoice's id.
     * @param  string  $type  Its type, as the account names them: `InvoicePayment` or `DonationPayment`.
     * @param  ?string  $publicComment  The comment its payer reads; null where none was written.
     * @param  string  $comment  An admin's own comment on it.
     */
    public function holdPayment(int $id, int $contactId, string $date, float $value, string $tender, ?string $methodId, array $allocatedTo, string $type = 'InvoicePayment', ?string $publicComment = null, string $comment = ''): void
    {
        $moment = substr($date, 0, 19);
        unset($this->payments[$id]);
        $this->payments[$id] = [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/payments/'.$id,
            'Value' => $value,
            'DocumentDate' => $moment.'+00:00',
            'Contact' => ['Id' => $contactId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/contacts/'.$contactId, 'Name' => 'Sample'],
            'CreatedDate' => $moment,
            'CreatedBy' => null,
            'UpdatedDate' => $moment,
            'UpdatedBy' => null,
            'Tender' => $tender === '' ? null : ['Id' => crc32($tender), 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/tenders/'.crc32($tender), 'Name' => $tender],
            'Comment' => $comment,
            'AllocatedValue' => (float) array_sum($allocatedTo),
            'RefundedAmount' => 0.0,
            'Type' => $type,
            'Donation' => $type === 'DonationPayment' ? ['Id' => $id * 10, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/donations/'.($id * 10)] : null,
            'PaymentMethodID' => $methodId ?? '',
            'PaymentOrigin' => 'Manual',
            'PaymentProgress' => 'Success',
        ];
        if ($publicComment !== null) {
            $this->payments[$id]['PublicComment'] = $publicComment;
        }
        $allocations = [];
        foreach ($allocatedTo as $invoice => $amount) {
            $allocations[] = [
                'Id' => $id * 100 + count($allocations),
                'Value' => $amount,
                'Invoice' => ['Id' => $invoice, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/invoices/'.$invoice],
                'InvoiceDate' => isset($this->invoices[$invoice]) ? $this->invoices[$invoice]['DocumentDate'] : $moment.'+00:00',
                'InvoiceNumber' => (string) (1000 + $invoice),
                'Payment' => ['Id' => $id, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/payments/'.$id],
                'PaymentDate' => $moment.'+00:00',
                'PaymentType' => $type,
            ];
        }
        $this->allocations[$id] = $allocations;
    }

    /**
     * Give some of a payment back, as the account does: the payment says how much, and an allocation of it
     * to the refund, with no invoice, is added to its allocations.
     *
     * @param  int  $paymentId  The payment.
     * @param  float  $amount  How much.
     * @param  string  $date  The refund's date and time, `Y-m-d\TH:i:s`.
     * @param  ?int  $refundId  The refund's id, for one refund allocated to more than one payment; null for one of its own.
     */
    public function refund(int $paymentId, float $amount, string $date, ?int $refundId = null): void
    {
        $payment = $this->payments[$paymentId];
        $this->payments[$paymentId]['RefundedAmount'] = (float) $payment['RefundedAmount'] + $amount;
        $refund = $refundId ?? $paymentId * 7;
        $this->allocations[$paymentId][] = [
            'Id' => $paymentId * 100 + 99,
            'Value' => $amount,
            'Payment' => ['Id' => $paymentId, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/payments/'.$paymentId],
            'PaymentDate' => $payment['DocumentDate'],
            'PaymentType' => $payment['Type'],
            'Refund' => ['Id' => $refund, 'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/refunds/'.$refund],
            'RefundDate' => substr($date, 0, 19).'+00:00',
        ];
    }

    /**
     * Remove an invoice, as when it is deleted on the account.
     *
     * @param  int  $id  Its id.
     */
    public function removeInvoice(int $id): void
    {
        unset($this->invoices[$id]);
    }

    /**
     * Remove a contact, as when it is deleted on the account.
     *
     * @param  int  $id  Its id.
     */
    public function remove(int $id): void
    {
        $this->contacts = array_values(array_filter($this->contacts, static fn (array $contact): bool => $contact['Id'] !== $id));
    }

    /**
     * Every request made, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return array_values(array_map(static fn (array $pair): Request => $pair[0], $this->http->recorded()->all()));
    }

    /**
     * The answer to one request, as the account gives it.
     *
     * @param  Request  $request  The request.
     */
    private function respond(Request $request): mixed
    {
        if ($this->beforeAnswer !== null) {
            ($this->beforeAnswer)($request);
        }
        if ($this->unreachable) {
            return Factory::response('', 503);
        }
        if ($request->url() === AccountApi::TOKEN_URL && $request->method() === 'POST' && $request->hasHeader('Authorization', 'Basic '.base64_encode('APIKEY:'.self::WRITE_KEY)) && $request->data() === ['grant_type' => 'client_credentials', 'scope' => 'auto']) {
            $this->writeTokensIssued++;

            return Factory::response([
                'access_token' => 'recorded-write-token-'.$this->writeTokensIssued,
                'token_type' => 'Bearer',
                'expires_in' => self::TOKEN_SECONDS,
                'refresh_token' => null,
                'Permissions' => [['AccountId' => self::ACCOUNT_ID, 'SecurityProfileId' => 1, 'AvailableScopes' => ['contacts_edit', 'finances_view', 'events_view', 'membership_levels_view']]],
            ]);
        }
        if ($request->url() === AccountApi::TOKEN_URL) {
            if ($request->method() !== 'POST' || ! $request->hasHeader('Authorization', 'Basic '.base64_encode('APIKEY:'.self::KEY)) || $request->data() !== ['grant_type' => 'client_credentials', 'scope' => 'auto']) {
                return Factory::response(['error' => 'invalid_client'], 401);
            }
            $this->tokensIssued++;

            return Factory::response([
                'access_token' => 'recorded-token-'.$this->tokensIssued,
                'token_type' => 'Bearer',
                'expires_in' => self::TOKEN_SECONDS,
                'refresh_token' => null,
                'Permissions' => [['AccountId' => self::ACCOUNT_ID, 'SecurityProfileId' => 1, 'AvailableScopes' => ['contacts_view', 'finances_view', 'events_view', 'membership_levels_view']]],
            ]);
        }
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $account = '/v2.3/accounts/'.self::ACCOUNT_ID;
        $signed = $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer recorded-token-'.$this->tokensIssued);
        if ($signed && $path === $account) {
            return Factory::response(['Id' => self::ACCOUNT_ID, 'Url' => 'https://api.wildapricot.org/v2.3'.$account, 'Name' => 'Sample account', 'Currency' => ['Code' => 'USD', 'Name' => 'US Dollar', 'Symbol' => '$'], 'TimeZone' => ['ZoneId' => 'Sample Standard Time', 'Name' => '(UTC-05:00) Sample', 'UtcOffset' => self::UTC_OFFSET_MINUTES]]);
        }
        if ($signed && $path === $account.'/membergroups') {
            return Factory::response($this->groups);
        }
        if ($signed && $path === $account.'/membershiplevels') {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if (($query['$count'] ?? null) === 'true') {
                return Factory::response(['Count' => count($this->levels)]);
            }
            $top = min(self::LEVEL_PAGE, (int) ($query['$top'] ?? self::LEVEL_PAGE));

            return Factory::response(array_slice($this->levels, (int) ($query['$skip'] ?? 0), $top));
        }
        if ($signed && $path === $account.'/contactfields') {
            $coded = array_map(static fn (string $name, string $code): array => ['Id' => crc32($name), 'FieldName' => $name, 'SystemCode' => $code, 'FieldType' => 'String', 'DisplayType' => 'SingleLine', 'IsSystem' => ! str_starts_with($code, 'custom-')], array_keys(self::FIELDS), array_values(self::FIELDS));

            return Factory::response([...$coded, ...array_map(static fn (string $name): array => ['Id' => crc32($name), 'FieldName' => $name, 'FieldType' => 'String', 'DisplayType' => 'SingleLine', 'IsSystem' => false], $this->uncodedFields)]);
        }
        $written = $this->writeResponse($request, $path);
        if ($written !== null) {
            return $written;
        }
        if ($signed && preg_match('#^'.preg_quote($account, '#').'/contacts/(\d+)$#', $path, $one) === 1) {
            $contact = $this->contactOf((int) $one[1]);

            return $contact === null ? Factory::response(['message' => 'Not found.'], 404) : Factory::response($contact);
        }
        $events = $this->eventResponse($request, $path);
        if ($events !== null) {
            return $events;
        }
        $money = $this->moneyResponse($request, $path);
        if ($money !== null) {
            return $money;
        }
        if ($path !== $account.'/contacts' || ! $signed) {
            return Factory::response(['message' => 'Not found.'], 404);
        }
        if ($this->contactsStatus !== null || $this->contactsBody !== null) {
            return Factory::response($this->contactsBody ?? '', $this->contactsStatus ?? 200);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if (($query['$async'] ?? null) !== 'false') {
            return Factory::response(['ResultId' => 'recorded-result', 'ResultUrl' => 'https://api.wildapricot.org/v2.3'.$account.'/contacts?resultId=recorded-result', 'State' => 'Waiting']);
        }
        // A count and a list of ids take the filter on the day a contact's profile last changed.
        $changed = is_string($query['$filter'] ?? null) && preg_match("/^'Profile last updated' ge (\d{4}-\d{2}-\d{2})$/", $query['$filter'], $day) === 1 ? $day[1] : null;
        $pool = $changed === null ? $this->contacts : array_values(array_filter($this->contacts, static fn (array $contact): bool => substr((string) $contact['ProfileLastUpdated'], 0, 10) >= $changed));
        if (($query['$count'] ?? null) === 'true') {
            return Factory::response(['Count' => count($pool)]);
        }
        if (($query['idsOnly'] ?? null) === 'true') {
            $ids = array_map(static fn (array $contact): int => $contact['Id'], $pool);
            // The account gives the ids in no order.
            usort($ids, static fn (int $one, int $other): int => crc32((string) $one) <=> crc32((string) $other));

            return Factory::response(['ContactIdentifiers' => $ids]);
        }
        $top = min(self::LIST_PAGE, max(1, (int) ($query['$top'] ?? self::LIST_PAGE)));
        $filter = $query['$filter'] ?? null;
        if (is_string($filter) && preg_match("/^Email eq '([^']*)'$/", $filter, $byEmail) === 1) {
            $found = array_values(array_filter($this->contacts, static fn (array $contact): bool => strtolower((string) $contact['Email']) === strtolower($byEmail[1])));

            return Factory::response(['Contacts' => array_slice($found, 0, $top)]);
        }
        if (is_string($filter)) {
            if (preg_match('/^Id in \[(\d+(?:,\d+)*)\]$/', $filter, $match) !== 1) {
                return Factory::response(['code' => 'Validation', 'message' => 'The filter cannot be read.'], 400);
            }
            $asked = array_map(intval(...), explode(',', $match[1]));
            $found = array_values(array_filter($this->contacts, static fn (array $contact): bool => in_array($contact['Id'], $asked, true)));

            return Factory::response(['Contacts' => array_slice($found, 0, $top)]);
        }

        return Factory::response(['code' => 'Validation', 'message' => 'This fake answers the list of contacts only by ids, as the plugin reads it.'], 400);
    }

    /**
     * The contact of an id, as it is held now; null for none.
     *
     * @param  int  $id  Its id.
     * @return ?array<string, mixed>
     */
    public function contactOf(int $id): ?array
    {
        foreach ($this->contacts as $contact) {
            if ($contact['Id'] === $id) {
                return $contact;
            }
        }

        return null;
    }

    /**
     * Have a contact's membership renew automatically, as its member can set it at the account.
     *
     * @param  int  $id  The contact's id.
     */
    public function renewsAutomatically(int $id): void
    {
        $this->renewalTypeOf($id, 'Automatic');
    }

    /**
     * Give a contact's membership a renewal type, as the account would show it.
     *
     * @param  int  $id  The contact's id.
     * @param  string  $type  The renewal type, any text, empty included.
     */
    public function renewalTypeOf(int $id, string $type): void
    {
        foreach ($this->contacts as $index => $contact) {
            if ($contact['Id'] === $id) {
                $this->contacts[$index]['MemberRenewalType'] = $type;
            }
        }
    }

    /**
     * The value of one of a contact's fields, by its name, as it is held now; null for none.
     *
     * @param  int  $id  The contact's id.
     * @param  string  $name  The field's name.
     */
    public function fieldOf(int $id, string $name): mixed
    {
        foreach ($this->contactOf($id)['FieldValues'] ?? [] as $field) {
            if (is_array($field) && ($field['FieldName'] ?? null) === $name) {
                return $field['Value'];
            }
        }

        return null;
    }

    /**
     * Every update and every making of a contact asked of it, in order.
     *
     * @return list<Request>
     */
    public function writes(): array
    {
        return array_values(array_filter($this->requests(), static fn (Request $request): bool => in_array($request->method(), ['PUT', 'POST'], true) && $request->url() !== AccountApi::TOKEN_URL));
    }

    /**
     * The answer to an update or the making of a contact, as the account gives it; null for any other
     * request. Only the token of the key that writes may write.
     *
     * @param  Request  $request  The request.
     * @param  string  $path  Its path.
     */
    private function writeResponse(Request $request, string $path): mixed
    {
        $account = '/v2.3/accounts/'.self::ACCOUNT_ID;
        $update = $request->method() === 'PUT' && preg_match('#^'.preg_quote($account, '#').'/contacts/(\d+)$#', $path, $match) === 1;
        $make = $request->method() === 'POST' && $path === $account.'/contacts';
        if (! $update && ! $make) {
            return null;
        }
        if (! $request->hasHeader('Authorization', 'Bearer recorded-write-token-'.$this->writeTokensIssued)) {
            return Factory::response(['message' => 'The token does not give access to this.'], 401);
        }
        if ($this->writeStatus !== null) {
            return Factory::response(['code' => 'Validation', 'message' => 'The write was refused.'], $this->writeStatus);
        }
        $body = $request->data();
        if ($make) {
            $id = self::FIRST_MADE_ID + count(array_filter($this->contacts, static fn (array $contact): bool => $contact['Id'] >= self::FIRST_MADE_ID));
            $level = is_array($body['MembershipLevel'] ?? null) ? (int) $body['MembershipLevel']['Id'] : null;
            $contact = self::contact($id, (string) ($body['FirstName'] ?? ''), new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $level, ['Email' => $body['Email'] ?? '', 'Last name' => $body['LastName'] ?? ''], ($body['MembershipEnabled'] ?? false) === true);
            $contact['Email'] = $body['Email'] ?? '';
            $contact['LastName'] = $body['LastName'] ?? '';
            $this->contacts[] = $contact;

            return Factory::response($contact);
        }
        foreach ($this->contacts as $index => $contact) {
            if ($contact['Id'] !== (int) $match[1]) {
                continue;
            }
            foreach (['MembershipEnabled', 'Status'] as $property) {
                if (array_key_exists($property, $body)) {
                    $contact[$property] = $body[$property];
                }
            }
            foreach (is_array($body['FieldValues'] ?? null) ? $body['FieldValues'] : [] as $given) {
                foreach ($contact['FieldValues'] as $at => $field) {
                    if ($field['FieldName'] === ($given['FieldName'] ?? null)) {
                        $contact['FieldValues'][$at]['Value'] = $given['Value'] ?? null;
                    }
                }
            }
            $this->contacts[$index] = $contact;

            return Factory::response($contact);
        }

        return Factory::response(['message' => 'Not found.'], 404);
    }

    /**
     * An event as the account gives one read by its id, with sample values: on its first moment and its
     * last, each with the account's offset, public, at a place, with one tag, no limit of its own, no
     * registration counted, a description of one paragraph, and no registration type; `$more` over that.
     *
     * @param  int  $id  Its id.
     * @param  string  $name  Its name.
     * @param  string  $start  Its first moment, as the account writes it.
     * @param  ?string  $end  Its last moment, as the account writes it; null for an empty one.
     * @param  array<string, mixed>  $more  Its other properties, over those.
     * @return array<string, mixed>
     */
    public static function event(int $id, string $name, string $start, ?string $end, array $more = []): array
    {
        $details = [
            'DescriptionHtml' => '<p>A sample event.</p>',
            'PaymentInstructions' => '',
            'TimeZone' => ['ZoneId' => 'Sample Standard Time', 'Name' => '(UTC-05:00) Sample', 'UtcOffset' => self::UTC_OFFSET_MINUTES],
            'RegistrationTypes' => [],
            'EventRegistrationFields' => [],
        ];

        return [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/events/'.$id,
            'Name' => $name,
            'EventType' => 'Regular',
            'StartDate' => $start,
            'StartTimeSpecified' => true,
            'EndDate' => $end ?? '',
            'EndTimeSpecified' => $end !== null,
            'Location' => 'Sample room',
            'RegistrationEnabled' => true,
            'AccessLevel' => 'Public',
            'Tags' => ['sample'],
            'RegistrationsLimit' => null,
            'ConfirmedRegistrationsCount' => 0,
            'PendingRegistrationsCount' => 0,
            'CheckedInAttendeesNumber' => 0,
            'HasEnabledRegistrationTypes' => true,
            'EventOrganizers' => [],
            'WaitListRegistrationCount' => 0,
            ...$more,
            'Details' => [...$details, ...(is_array($more['Details'] ?? null) ? $more['Details'] : [])],
        ];
    }

    /**
     * A registration type of an event, as the account gives one: enabled, open to an availability at a
     * base price, with no limit of its own; a type opened by a code carries its code.
     *
     * @param  int  $id  Its id.
     * @param  string  $availability  `Everyone`, `MembersOnly` or `CodeRequired`.
     * @param  float  $price  Its base price.
     * @param  array<string, mixed>  $more  Its other properties, over those.
     * @return array<string, mixed>
     */
    public static function ticket(int $id, string $availability, float $price, array $more = []): array
    {
        return [
            'Id' => $id,
            'Url' => 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID.'/eventregistrationtypes/'.$id,
            'IsEnabled' => true,
            'EventId' => 0,
            'Name' => 'Sample ticket '.$id,
            'Description' => '',
            'BasePrice' => $price,
            'GuestPrice' => 0.0,
            'Availability' => $availability,
            'RegistrationCode' => $availability === 'CodeRequired' ? self::REGISTRATION_CODE : null,
            'AvailableForMembershipLevels' => null,
            'MaximumRegistrantsCount' => null,
            'GuestRegistrationPolicy' => 'Disabled',
            'UnavailabilityPolicy' => 'Hide',
            'CancellationBehaviour' => 'Allow',
            ...$more,
        ];
    }

    /**
     * A registration of an event, as the account gives one asked with its details: of a contact on a
     * registration type, with a status, no guest, its fee and what was paid, its invoice, a memo and its
     * answers to the registration form.
     *
     * @param  int  $id  Its id.
     * @param  int  $eventId  Its event.
     * @param  int  $contactId  Its contact.
     * @param  int  $typeId  Its registration type.
     * @param  string  $status  Its status, as the account names them.
     * @param  array<string, mixed>  $more  Its other properties, over those.
     * @return array<string, mixed>
     */
    public static function registration(int $id, int $eventId, int $contactId, int $typeId, string $status = 'Paid', array $more = []): array
    {
        $account = 'https://api.wildapricot.org/v2.3/accounts/'.self::ACCOUNT_ID;

        return [
            'Id' => $id,
            'Url' => $account.'/eventregistrations/'.$id,
            'Event' => ['Id' => $eventId, 'Url' => $account.'/events/'.$eventId, 'Name' => 'Sample'],
            'Contact' => ['Id' => $contactId, 'Url' => $account.'/contacts/'.$contactId, 'Name' => 'Sample'],
            'RegistrationType' => ['Id' => $typeId, 'Url' => $account.'/eventregistrationtypes/'.$typeId, 'Name' => 'Sample ticket'],
            'RegistrationTypeId' => $typeId,
            'GuestRegistrationsSummary' => ['NumberOfGuests' => 0, 'NumberOfGuestsCheckedIn' => 0, 'GuestRegistrations' => []],
            'Invoice' => $status === 'Paid' ? ['Id' => 500000 + $id, 'Url' => $account.'/invoices/'.(500000 + $id)] : null,
            'DisplayName' => 'Sample',
            'Organization' => '',
            'ShowToPublic' => false,
            'IsCheckedIn' => false,
            'CheckInStatusChangeDate' => null,
            'CheckInStatusChangedBy' => null,
            'RegistrationFee' => 10.0,
            'PaidSum' => $status === 'Paid' ? 10.0 : 0.0,
            'IsPaid' => $status === 'Paid',
            'Status' => $status,
            'Memo' => self::REGISTRATION_WORDS,
            'RegistrationDate' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\\TH:i:s'),
            'OnWaitlist' => $status === 'OnWaitlist',
            'IsGuestRegistration' => false,
            'RegistrationFields' => [['FieldName' => 'Comments', 'Value' => self::REGISTRATION_WORDS, 'SystemCode' => 'custom-40000001']],
            ...$more,
        ];
    }

    /**
     * Hold an event, as it is read by its id, with its registrations.
     *
     * @param  array<string, mixed>  $event  The event.
     * @param  array<string, mixed>  ...$registrations  Its registrations, with their form's answers.
     */
    public function holdEvent(array $event, array ...$registrations): void
    {
        $id = (int) $event['Id'];
        $this->events[$id] = $event;
        $this->registrations[$id] = array_values($registrations);
    }

    /**
     * Remove an event, as when it is deleted on the account.
     *
     * @param  int  $id  Its id.
     */
    public function removeEvent(int $id): void
    {
        unset($this->events[$id], $this->registrations[$id]);
    }

    /**
     * Add a registration to an event already held, as when someone registers on the account.
     *
     * @param  int  $eventId  The event.
     * @param  array<string, mixed>  $registration  The registration.
     */
    public function addRegistration(int $eventId, array $registration): void
    {
        $this->registrations[$eventId][] = $registration;
    }

    /**
     * The answer to a request for events or their registrations, as the account gives it; null for any
     * other request.
     *
     * @param  Request  $request  The request.
     * @param  string  $path  Its path.
     */
    private function eventResponse(Request $request, string $path): mixed
    {
        $account = '/v2.3/accounts/'.self::ACCOUNT_ID;
        if (preg_match('#^'.preg_quote($account, '#').'/(events|eventregistrations)(?:/(\d+))?$#', $path, $match) !== 1) {
            return null;
        }
        if ($request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer recorded-token-'.$this->tokensIssued)) {
            return Factory::response(['message' => 'Not found.'], 404);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if ($match[1] === 'eventregistrations') {
            $eventId = (int) ($query['eventId'] ?? 0);
            if (! isset($this->events[$eventId])) {
                return Factory::response([]);
            }
            $listed = array_values(array_filter($this->registrations[$eventId] ?? [], static fn (array $registration): bool => ($query['includeWaitlist'] ?? 'false') === 'true' || $registration['OnWaitlist'] !== true));
            if (($query['$count'] ?? null) === 'true') {
                return Factory::response(['Count' => count($listed)]);
            }
            if (($query['includeDetails'] ?? null) === 'true') {
                return Factory::response($listed);
            }

            // Without its details a row carries neither its guests' summary nor its invoice.
            return Factory::response(array_map(static function (array $registration): array {
                unset($registration['GuestRegistrationsSummary'], $registration['Invoice'], $registration['ParentRegistration']);

                return $registration;
            }, $listed));
        }
        if (isset($match[2])) {
            $event = $this->events[(int) $match[2]] ?? null;

            return $event === null ? Factory::response(['message' => 'Not found.'], 404) : Factory::response($event);
        }
        if (($query['$count'] ?? null) === 'true') {
            return Factory::response(['Count' => count($this->events)]);
        }
        if (($query['$async'] ?? null) !== 'false') {
            return Factory::response(['ResultId' => 'recorded-result', 'ResultUrl' => 'https://api.wildapricot.org/v2.3'.$account.'/events?resultId=recorded-result', 'State' => 'Waiting']);
        }
        $skip = max(0, (int) ($query['$skip'] ?? 0));
        $top = min(self::LIST_PAGE, max(1, (int) ($query['$top'] ?? self::LIST_PAGE)));
        $page = array_map(static fn (array $event): array => array_intersect_key($event, array_flip(self::EVENT_LISTED)), array_slice(array_values($this->events), $skip, $top));

        return Factory::response(['Events' => $page]);
    }

    /**
     * The answer to a request for invoices, payments or allocations, as the account gives it; null for any
     * other request.
     *
     * @param  Request  $request  The request.
     * @param  string  $path  Its path.
     */
    private function moneyResponse(Request $request, string $path): mixed
    {
        $account = '/v2.3/accounts/'.self::ACCOUNT_ID;
        if (preg_match('#^'.preg_quote($account, '#').'/(invoices|payments|paymentAllocations)(?:/(\d+))?$#', $path, $match) !== 1) {
            return null;
        }
        if ($request->method() !== 'GET' || ! $request->hasHeader('Authorization', 'Bearer recorded-token-'.$this->tokensIssued)) {
            return Factory::response(['message' => 'Not found.'], 404);
        }
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        if ($match[1] === 'paymentAllocations') {
            return Factory::response($this->allocations[(int) ($query['PaymentId'] ?? 0)] ?? []);
        }
        $invoices = $match[1] === 'invoices';
        $documents = $invoices ? $this->invoices : $this->payments;
        if (isset($match[2])) {
            $document = $documents[(int) $match[2]] ?? null;

            return $document === null ? Factory::response(['message' => 'Not found.'], 404) : Factory::response($document);
        }
        $contact = isset($query['contactId']) ? (int) $query['contactId'] : null;
        $since = is_string($query['StartDate'] ?? null) ? $query['StartDate'] : null;
        $ofContact = array_values(array_filter($documents, static fn (array $document): bool => ($contact === null || $document['Contact']['Id'] === $contact) && ($since === null || substr((string) $document['DocumentDate'], 0, 10) >= $since)));
        // Newest first, by the document's date.
        usort($ofContact, static fn (array $one, array $other): int => [$other['DocumentDate'], $other['Id']] <=> [$one['DocumentDate'], $one['Id']]);
        if (($query['$count'] ?? null) === 'true') {
            return Factory::response(['Count' => count($ofContact)]);
        }
        $voided = static fn (array $document): bool => isset($document['VoidedDate']);
        $skip = max(0, (int) ($query['$skip'] ?? 0));
        $top = min(self::LIST_PAGE, max(1, (int) ($query['$top'] ?? self::LIST_PAGE)));
        if (($query['idsOnly'] ?? null) === 'true') {
            if ($invoices) {
                return Factory::response(['InvoiceIdentifiers' => array_map(static fn (array $document): int => $document['Id'], array_values(array_filter($ofContact, static fn (array $document): bool => ! $voided($document))))]);
            }

            return Factory::response(['PaymentIdentifiers' => array_map(static fn (array $document): int => $document['Id'], array_slice($ofContact, $skip, $top))]);
        }
        $listed = $invoices && ($query['includeVoided'] ?? null) !== 'true' ? array_values(array_filter($ofContact, static fn (array $document): bool => ! $voided($document))) : $ofContact;
        $page = array_map(static function (array $document): array {
            unset($document['OrderDetails']);

            return $document;
        }, array_slice($listed, $skip, $top));

        return Factory::response([$invoices ? 'Invoices' : 'Payments' => $page]);
    }
}
